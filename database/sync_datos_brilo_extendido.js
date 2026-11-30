/**
 * sync_datos_brilo_extendido.js
 *
 * Migración única + sync de campos extendidos de Brilo → RDS:
 *
 *   expediente_datos_personales (nuevas columnas):
 *     nombre_padre, nombre_madre, nombre_conyuge, estatura_mts, peso_lbs,
 *     senales_especiales, es_discapacitado, tipo_discapacidad,
 *     num_seguro_vida, num_ansp, fecha_titulo_ansp, nivel_academico
 *
 *   expediente_certificaciones (tabla nueva):
 *     constancia_medica, fecha_constancia_medica, constancia_psicologica,
 *     fecha_constancia_psicologica, prueba_poligrafo, prueba_alcohol,
 *     capacitado_seg, fue_policia, num_en_inst_policial, fecha_rep_policia,
 *     solvencia_policial, fecha_solvencia_policial, antecedentes_penales,
 *     fecha_antecedentes_penales, certificado_estudio_original
 *
 *   expediente_documentos (nuevos tipos, fill-only):
 *     licencia_conducir  (numero + fecha_vencimiento)
 *     portacion_arma     (numero + fecha_vencimiento)
 *
 * Solo escribe campos vacíos (fill-only), nunca pisa datos ingresados manualmente.
 *
 * Uso:
 *   node database/sync_datos_brilo_extendido.js            → dry-run (muestra plan)
 *   node database/sync_datos_brilo_extendido.js --apply    → aplica cambios
 *   node database/sync_datos_brilo_extendido.js --todos    → incluye inactivos (default: solo activos)
 */
require('dotenv').config({ path: require('path').join(__dirname, '..', '.env') });

const sql      = require('mssql');
const { Pool } = require('pg');

const APPLY   = process.argv.includes('--apply');
const TODOS   = process.argv.includes('--todos');  // incluir inactivos

const MSSQL_CFG = {
  user:     process.env.DB_USERNAME_ORIGEN,
  password: process.env.DB_PASSWORD_ORIGEN,
  server:   process.env.DB_HOST_ORIGEN,
  port:     Number(process.env.DB_PORT_ORIGEN) || 2033,
  database: process.env.DB_DATABASE_ORIGEN,
  options:  { trustServerCertificate: true, encrypt: false, connectTimeout: 15000 },
  requestTimeout: 180000,
};

const PG_CORE = {
  host:     process.env.DB_HOST,
  port:     Number(process.env.DB_PORT) || 5432,
  database: process.env.DB_DATABASE,
  user:     process.env.DB_USERNAME,
  password: process.env.DB_PASSWORD,
  ssl:      { rejectUnauthorized: false },
};

const PG_RRHH = { ...PG_CORE, database: 'rrhh_db' };

function NIVEL_ACADEMICO_MAP(raw) {
  if (!raw) return null;
  const v = String(raw).trim().toUpperCase();
  if (['BASICA', 'PRIMARIA', 'NOVENO'].some(x => v.startsWith(x) || v === x)) return 'primaria';
  if (v.includes('BACHILLER')) return 'bachillerato';
  if (v.includes('TECNICO') || v.includes('TÉCNICO')) return 'tecnico';
  if (v.includes('UNIVERSITARI') || v.includes('UNIVERSIDAD') || v.includes('LICENCIADO') || v.includes('INGENIERO')) return 'universitario';
  if (v.includes('PROFESIONAL GRADUADO') || v.includes('GRADUADO')) return 'universitario';
  if (v.includes('POSGRADO') || v.includes('POST')) return 'posgrado';
  if (v.includes('MAESTRIA') || v.includes('MAESTRÍA')) return 'maestria';
  if (v.includes('DOCTORADO')) return 'doctorado';
  return null;
}

const ts    = () => new Date().toTimeString().slice(0, 8);
const log   = s  => console.log(`[${ts()}] ${s}`);
const clean = (s, max = 150) => !s ? null : String(s).trim().replace(/\s+/g, ' ').slice(0, max) || null;
const bool  = v  => v == null ? null : (v === 1 || v === true);
const fmtDate = d => {
  if (!d) return null;
  try { return new Date(d).toISOString().split('T')[0]; } catch { return null; }
};

async function main() {
  log(`=== sync_datos_brilo_extendido ${APPLY ? '[APLICANDO]' : '[DRY-RUN]'} ===`);
  if (!APPLY) log('  Pasa --apply para aplicar cambios');

  const pool = await sql.connect(MSSQL_CFG);
  const pgCore = new Pool(PG_CORE);
  const pgRrhh = new Pool(PG_RRHH);
  await pgCore.query('SELECT 1');
  await pgRrhh.query('SELECT 1');
  log('Conexiones ok.\n');

  try {
    // ── 1. Consultar Brilo ──────────────────────────────────────────────────
    const actFilter = TODOS ? '' : 'WHERE e.empActivo = 1';
    log(`Consultando Brilo (${TODOS ? 'todos' : 'solo activos'})...`);
    const { recordset: briloEmps } = await pool.request().query(`
      SELECT
        e.empCodigo,
        -- Datos personales extendidos
        e.empNomPadre, e.empNomMadre, e.empNomConyugePareja,
        e.empEstaturaMts, e.empPesoLbs,
        e.empSenalesEspeciales,
        e.empEsDiscapacitado, e.empDiscapacidad,
        e.empNumSeguroVida,
        e.empNumANSP, e.empFechaTituloANSP,
        e.empNivelAcademico,
        -- Certificaciones
        e.empTieneConstanciaMedica, e.empFechaConstanciaMedica,
        e.empTieneConstanciaPsicologica, e.empFechaConstanciaPsicologica,
        e.empTienePruebaPoligrafo,
        e.empTienePruebaAlcohol,
        e.empCapacitadoAgnSeg,
        e.empFuePolicia, e.empNumEnInstPolicial, e.empFecRepPolicia,
        e.empTieneSolvenciaPolicia, e.empFechaSolvenciaPolicial,
        e.empTieneConstAntecPenales, e.empFechaAntecedentesPenales,
        e.empCetificadoEstudioEsOriginal,
        -- Documentos: licencia conducir
        e.empNumLicenciaConducir, e.empFechaVencLicenciaConducir,
        -- Documentos: portación arma
        e.empNumLicPortacionArma, e.empFecVencLicPortacionArma
      FROM olComun.dbo.Empleados e WITH (NOLOCK)
      ${actFilter}
      AND e.empCodigo IS NOT NULL
    `);
    log(`  → ${briloEmps.length} empleados en Brilo`);

    // ── 2. Mapa código → id RDS ─────────────────────────────────────────────
    const { rows: rdsCodigos } = await pgCore.query('SELECT id, codigo FROM empleados');
    const codigoToId = {};
    rdsCodigos.forEach(r => { codigoToId[String(r.codigo).trim()] = Number(r.id); });
    log(`  → ${rdsCodigos.length} empleados en RDS\n`);

    // ── 3. Estado actual en rrhh_db ─────────────────────────────────────────
    const [dpRows, certRows, docsRows] = await Promise.all([
      pgRrhh.query(`SELECT empleado_id, nombre_padre, nombre_madre, nombre_conyuge,
                           estatura_mts, peso_lbs, senales_especiales,
                           es_discapacitado, tipo_discapacidad, num_seguro_vida,
                           num_ansp, fecha_titulo_ansp, nivel_academico
                    FROM expediente_datos_personales`),
      pgRrhh.query(`SELECT empleado_id FROM expediente_certificaciones`),
      pgRrhh.query(`SELECT empleado_id, tipo FROM expediente_documentos
                    WHERE tipo IN ('licencia_conducir','portacion_arma')`),
    ]);

    const dpMap   = {};
    dpRows.rows.forEach(r => { dpMap[Number(r.empleado_id)] = r; });

    const certSet = new Set(certRows.rows.map(r => Number(r.empleado_id)));

    const docSet  = new Set(docsRows.rows.map(r => `${Number(r.empleado_id)}:${r.tipo}`));

    const ahora = new Date().toISOString();
    const stats = { dp: 0, cert: 0, docs: 0, sinMatch: 0 };

    for (const e of briloEmps) {
      const codigo = clean(e.empCodigo, 20);
      const empId  = codigoToId[codigo];
      if (!empId) { stats.sinMatch++; continue; }

      // ── DATOS PERSONALES EXTENDIDOS ───────────────────────────────────────
      const dp = dpMap[empId] || {};
      const dpUpdates = {};

      const nomPadre  = clean(e.empNomPadre, 150);
      const nomMadre  = clean(e.empNomMadre, 150);
      const nomConyug = clean(e.empNomConyugePareja, 150);
      const estatura  = e.empEstaturaMts != null ? parseFloat(e.empEstaturaMts) : null;
      const peso      = e.empPesoLbs     != null ? parseFloat(e.empPesoLbs)     : null;
      const senales   = clean(e.empSenalesEspeciales, 500);
      const disca     = bool(e.empEsDiscapacitado);
      const tDiscap   = clean(e.empDiscapacidad, 150);
      const segVida   = clean(e.empNumSeguroVida, 50);
      const ansp      = clean(e.empNumANSP, 50);
      const fAnsp     = fmtDate(e.empFechaTituloANSP);
      const nivel     = NIVEL_ACADEMICO_MAP(e.empNivelAcademico);

      if (nomPadre  && !dp.nombre_padre?.trim())       dpUpdates.nombre_padre   = nomPadre;
      if (nomMadre  && !dp.nombre_madre?.trim())       dpUpdates.nombre_madre   = nomMadre;
      if (nomConyug && !dp.nombre_conyuge?.trim())     dpUpdates.nombre_conyuge = nomConyug;
      if (estatura  != null && dp.estatura_mts == null) dpUpdates.estatura_mts  = estatura;
      if (peso      != null && dp.peso_lbs     == null) dpUpdates.peso_lbs      = peso;
      if (senales   && !dp.senales_especiales?.trim()) dpUpdates.senales_especiales = senales;
      if (disca     != null && dp.es_discapacitado == null) dpUpdates.es_discapacitado = disca;
      if (tDiscap   && !dp.tipo_discapacidad?.trim())  dpUpdates.tipo_discapacidad = tDiscap;
      if (segVida   && !dp.num_seguro_vida?.trim())    dpUpdates.num_seguro_vida = segVida;
      if (ansp      && !dp.num_ansp?.trim())           dpUpdates.num_ansp        = ansp;
      if (fAnsp     && !dp.fecha_titulo_ansp)          dpUpdates.fecha_titulo_ansp = fAnsp;
      if (nivel     && !dp.nivel_academico?.trim())    dpUpdates.nivel_academico  = nivel;

      if (Object.keys(dpUpdates).length > 0) {
        if (APPLY) {
          if (dp.empleado_id != null) {
            const cols = Object.keys(dpUpdates);
            const vals = Object.values(dpUpdates);
            const set  = cols.map((c, i) => `${c}=$${i + 1}`).join(', ');
            await pgRrhh.query(
              `UPDATE expediente_datos_personales SET ${set}, updated_at=$${vals.length + 1}
               WHERE empleado_id=$${vals.length + 2}`,
              [...vals, ahora, empId]
            );
          } else {
            const cols = ['empleado_id', ...Object.keys(dpUpdates), 'created_at', 'updated_at'];
            const vals = [empId, ...Object.values(dpUpdates), ahora, ahora];
            const phs  = vals.map((_, i) => `$${i + 1}`).join(', ');
            await pgRrhh.query(
              `INSERT INTO expediente_datos_personales (${cols.join(', ')}) VALUES (${phs})
               ON CONFLICT (empleado_id) DO UPDATE SET
               ${Object.keys(dpUpdates).map((c, i) => `${c}=EXCLUDED.${c}`).join(', ')},
               updated_at=EXCLUDED.updated_at`,
              vals
            );
          }
        }
        stats.dp++;
      }

      // ── CERTIFICACIONES ───────────────────────────────────────────────────
      const certData = {
        constancia_medica:              bool(e.empTieneConstanciaMedica),
        fecha_constancia_medica:        fmtDate(e.empFechaConstanciaMedica),
        constancia_psicologica:         bool(e.empTieneConstanciaPsicologica),
        fecha_constancia_psicologica:   fmtDate(e.empFechaConstanciaPsicologica),
        prueba_poligrafo:               bool(e.empTienePruebaPoligrafo),
        prueba_alcohol:                 bool(e.empTienePruebaAlcohol),
        capacitado_seg:                 bool(e.empCapacitadoAgnSeg),
        fue_policia:                    bool(e.empFuePolicia),
        num_en_inst_policial:           clean(e.empNumEnInstPolicial, 100),
        fecha_rep_policia:              fmtDate(e.empFecRepPolicia),
        solvencia_policial:             bool(e.empTieneSolvenciaPolicia),
        fecha_solvencia_policial:       fmtDate(e.empFechaSolvenciaPolicial),
        antecedentes_penales:           bool(e.empTieneConstAntecPenales),
        fecha_antecedentes_penales:     fmtDate(e.empFechaAntecedentesPenales),
        certificado_estudio_original:   bool(e.empCetificadoEstudioEsOriginal),
      };

      // Si algún campo de Brilo tiene valor y el empleado NO tiene fila en certificaciones
      const tieneCertData = Object.values(certData).some(v => v != null);
      if (tieneCertData && !certSet.has(empId)) {
        if (APPLY) {
          const nonNull = Object.entries(certData).filter(([, v]) => v != null);
          const cols    = ['empleado_id', ...nonNull.map(([k]) => k), 'aud_usuario', 'created_at', 'updated_at'];
          const vals    = [empId, ...nonNull.map(([, v]) => v), 'sync_datos_brilo_extendido', ahora, ahora];
          const phs     = vals.map((_, i) => `$${i + 1}`).join(', ');
          await pgRrhh.query(
            `INSERT INTO expediente_certificaciones (${cols.join(', ')}) VALUES (${phs})
             ON CONFLICT (empleado_id) DO NOTHING`,
            vals
          );
          certSet.add(empId);
        }
        stats.cert++;
      }

      // ── LICENCIA DE CONDUCIR ──────────────────────────────────────────────
      const numLic  = clean(e.empNumLicenciaConducir, 50);
      const vencLic = fmtDate(e.empFechaVencLicenciaConducir);
      if (numLic && !docSet.has(`${empId}:licencia_conducir`)) {
        if (APPLY) {
          await pgRrhh.query(
            `INSERT INTO expediente_documentos
               (empleado_id, tipo, numero, fecha_vencimiento, notas, created_at, updated_at)
             VALUES ($1, 'licencia_conducir', $2, $3, 'sync:brilo', $4, $4)`,
            [empId, numLic, vencLic, ahora]
          );
          docSet.add(`${empId}:licencia_conducir`);
        }
        stats.docs++;
      }

      // ── PORTACIÓN DE ARMA ─────────────────────────────────────────────────
      const numArma  = clean(e.empNumLicPortacionArma, 50);
      const vencArma = fmtDate(e.empFecVencLicPortacionArma);
      if (numArma && !docSet.has(`${empId}:portacion_arma`)) {
        if (APPLY) {
          await pgRrhh.query(
            `INSERT INTO expediente_documentos
               (empleado_id, tipo, numero, fecha_vencimiento, notas, created_at, updated_at)
             VALUES ($1, 'portacion_arma', $2, $3, 'sync:brilo', $4, $4)`,
            [empId, numArma, vencArma, ahora]
          );
          docSet.add(`${empId}:portacion_arma`);
        }
        stats.docs++;
      }
    }

    console.log('\n=== RESULTADO ===');
    console.log(`  Datos personales extendidos actualizados : ${stats.dp}`);
    console.log(`  Certificaciones insertadas               : ${stats.cert}`);
    console.log(`  Documentos nuevos (lic/arma) insertados  : ${stats.docs}`);
    console.log(`  Sin match en RDS                         : ${stats.sinMatch}`);
    if (!APPLY) console.log('\n⚠️  DRY-RUN — pasa --apply para aplicar cambios.');
    else console.log('\n✅ Cambios aplicados correctamente.');

  } finally {
    await Promise.all([pool.close(), pgCore.end(), pgRrhh.end()]).catch(() => {});
    log('Conexiones cerradas.');
  }
}

main().catch(err => { console.error('ERROR FATAL:', err.message ?? err); process.exit(1); });
