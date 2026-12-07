/**
 * sync_empleados_to_rds.js
 *
 * SQL Server (olcomun) → RDS PostgreSQL (core_db + rrhh_db)
 *
 * Sincroniza en dos fases:
 *
 *  FASE 1 — Empleados (core_db)
 *    - Empleado YA existe en RDS  (match por codigo) → actualiza departamento, cargo, salario, etc.
 *    - Empleado NO existe en RDS  + activo en Brilo  → inserta completo
 *
 *  FASE 2 — Expediente completo (rrhh_db) — solo activos
 *    - expediente_datos_personales : fecha_nacimiento, genero, estado_civil, lugar_nacimiento,
 *                                    grupo_sanguineo, profesion, domicilio, nacionalidad
 *    - expediente_documentos       : ISSS, AFP, NIT, DUI (lugar+fecha expedición+vencimiento)
 *    - expediente_contactos        : celular, teléfono casa, contacto de emergencia
 *    - expediente_cuentas_banco    : cuenta bancaria
 *    - expediente_direcciones      : dirección de residencia
 *
 * Todas las escrituras de expediente son "fill-only": solo rellena campos vacíos;
 * nunca sobreescribe datos que el equipo RRHH ya haya ingresado manualmente.
 *
 *  FASE 3 — Cuentas de usuario (core_db)
 *    - Empleados activos sin user_id y con email → crea usuario con contraseña
 *      predeterminada C@dejo2026 (force_password_change = true) y asigna
 *      rol "Empleado" (id=24, sistema Recursos Humanos).
 *    - Si el email ya existe en users, solo vincula el user_id existente.
 *
 * Uso:
 *   node database/sync_empleados_to_rds.js                    (ejecuta las 3 fases)
 *   node database/sync_empleados_to_rds.js --dry-run          (muestra conteos, no escribe)
 *   node database/sync_empleados_to_rds.js --skip-expediente  (omite fase 2)
 *   node database/sync_empleados_to_rds.js --skip-cuentas     (omite fase 3)
 */

require('dotenv').config({ path: require('path').join(__dirname, '..', '.env') });

const sql      = require('mssql');
const { Pool } = require('pg');
const bcrypt   = require('bcryptjs');
const { execSync } = require('child_process');
const path     = require('path');
const { createLogger } = require('./_dbLogger');
const dbLog = createLogger('sync_empleados_to_rds.js');

const ARTISAN  = path.join(__dirname, '..', 'artisan');
const PHP_BINS = [
  process.env.PHP_BINARY,
  'C:\\Users\\administrator\\.config\\herd\\bin\\php83\\php.exe',
  'C:\\Users\\administrator\\.config\\herd\\bin\\php84\\php.exe',
  'php',
].filter(Boolean);

function findPhp() {
  for (const bin of PHP_BINS) {
    try { execSync(`"${bin}" -r "echo 1;"`, { stdio: 'pipe', timeout: 5000 }); return bin; }
    catch { /* intentar siguiente */ }
  }
  return 'php';
}
const PHP_BIN = findPhp();

function enviarBienvenida(email, nombre) {
  const safeEmail  = email.replace(/"/g, '');
  const safeNombre = nombre.replace(/"/g, '');
  try {
    execSync(
      `"${PHP_BIN}" "${ARTISAN}" rrhh:bienvenida-email "${safeEmail}" "${safeNombre}"`,
      { timeout: 30000, stdio: 'inherit' }
    );
  } catch (err) {
    log(`  ⚠ No se pudo enviar bienvenida a ${email}: ${err.message}`);
  }
}

function fmtDate(d) {
  if (!d) return null;
  if (d instanceof Date) return d.toISOString().split('T')[0];
  return String(d).split('T')[0];
}

// ── SQL Server ────────────────────────────────────────────────────────────────
const MSSQL_CFG = {
  user:     process.env.DB_USERNAME_ORIGEN,
  password: process.env.DB_PASSWORD_ORIGEN,
  server:   process.env.DB_HOST_ORIGEN,
  port:     Number(process.env.DB_PORT_ORIGEN) || 2033,
  database: process.env.DB_DATABASE_ORIGEN,
  options: { trustServerCertificate: true, encrypt: false, connectTimeout: 15000 },
  requestTimeout: 180000,
};

// ── RDS PostgreSQL core_db ────────────────────────────────────────────────────
const PG_CFG = {
  host:     process.env.DB_HOST,
  port:     Number(process.env.DB_PORT) || 5432,
  database: process.env.DB_DATABASE,
  user:     process.env.DB_USERNAME,
  password: process.env.DB_PASSWORD,
  ssl: { rejectUnauthorized: false },
  connectionTimeoutMillis: 30000,
  idleTimeoutMillis: 600000,
  query_timeout: 60000,
  keepAlive: true,
  keepAliveInitialDelayMillis: 10000,
};

// ── RDS PostgreSQL rrhh_db ────────────────────────────────────────────────────
const PG_RRHH_CFG = { ...PG_CFG, database: 'rrhh_db' };

// ── Catálogos Brilo ───────────────────────────────────────────────────────────
const AFP_NAMES = { 4: 'AFP CRECER', 5: 'AFP CONFIA', 6: 'IPSFA', 9: 'ISSS-IVM' };

const BANCO_NAMES = {
  1: 'BANCO CUSCATLAN', 2: 'BANCO AGRICOLA', 3: 'BANCO DAVIVIENDA',
  4: 'BANCO PROMERICA', 5: 'BANCO AMERICA CENTRAL', 7: 'BANCO HIPOTECARIO',
  9: 'CITIBANK', 10: 'BANCO ZAMERICANO', 11: 'BANCO G&T',
  12: 'BANCO DE FOMENTO AGROPECUARIO', 13: 'BANCO MULTIVALORES',
  16: 'PROCREDIT', 18: 'BANCO VIRTUAL', 23: 'BANCO AZUL',
  24: 'BANCO ATLANTIDA', 25: 'BANCO INDUSTRIAL',
};

// Brilo empEstadoCivil (int) → valor de nuestro sistema
const ESTADO_CIVIL = { 0: 'soltero', 1: 'casado', 2: 'divorciado', 3: 'viudo', 5: 'acompañado' };

// Brilo empNivelAcademico (texto) → nivel
function mapNivelAcademico(raw) {
  if (!raw) return null;
  const v = String(raw).trim().toUpperCase();
  if (['BASICA', 'PRIMARIA', 'NOVENO', 'BACHILLERATO BASICO'].some(x => v.startsWith(x) || v === x)) return 'primaria';
  if (v.includes('BACHILLER')) return 'bachillerato';
  if (v.includes('TECNICO') || v.includes('TÉCNICO')) return 'tecnico';
  if (v.includes('UNIVERSITARI') || v.includes('UNIVERSIDAD') || v.includes('LICENCIADO') || v.includes('INGENIERO')) return 'universitario';
  if (v.includes('PROFESIONAL GRADUADO') || v.includes('GRADUADO')) return 'universitario';
  if (v.includes('POSGRADO') || v.includes('POST')) return 'posgrado';
  if (v.includes('MAESTRIA') || v.includes('MAESTRÍA')) return 'maestria';
  if (v.includes('DOCTORADO')) return 'doctorado';
  return null;
}

const bool = v => v == null ? null : (v === 1 || v === true);

// ── Mapeo depCodigo → codigo sucursal ─────────────────────────────────────────
const DEP_SUCURSAL_MAP = {
  'C_Administración': 'SUC-CM',
  'C_LOGISTICA':      'SUC-CM',
  'C_MANTTO':         'SUC-CM',
  'C_Mercadeo':       'SUC-CM',
  'C_Producción':     'SUC-CM',
  'C_Produccion_R':   'SUC-CM',
  'C_Ventas':         'SUC-CM',
  'DPT0001':          'SUC-CM',
  'DPT0004':          'SUC-CM',
  'PROD':             'SUC-CM',
  'RT-001':           'SUC-ZR',
  'DPT0002':          'SUC-AE1',
  'DPT0003':          'SUC-AE2',
  'MAL-AE':           'SUC0015',
  'DPT0006':          'SUC-PV',
  'DPT0007':          'SUC-SE',
  'DPT0008':          'SUC-HZ',
  'DPT0009':          'SUC-OP',
  'DTP00010':         'SUC-GU',
  'RT-003':           'SUC-LL',
};

// ── Mapeo depCodigo → departamento_id en RDS ──────────────────────────────────
const DEP_DEPARTAMENTO_MAP = {
  'C_LOGISTICA':      14,
  'C_MANTTO':         28,
  'C_Mercadeo':        9,
  'C_Producción':      6,
  'C_Produccion_R':   16,
  'C_Ventas':         30,
  'DPT0001':          15,
  'DPT0002':          25,
  'DPT0003':          26,
  'DPT0004':          30,
  'DPT0006':          22,
  'DPT0007':          23,
  'DPT0008':          19,
  'DPT0009':          21,
  'EVE-EXT':          29,
  'EVE-INT':          29,
  'MAL-AE':           27,
  'PROD':              6,
  'RT-001':           24,
  'RT-003':           20,
  'DTP00010':         18,
};

const DRY_RUN           = process.argv.includes('--dry-run');
const SKIP_EXPEDIENTE   = process.argv.includes('--skip-expediente');
const SKIP_CUENTAS      = process.argv.includes('--skip-cuentas');
const BATCH             = 50;
const DEFAULT_PASSWORD  = process.env.DEFAULT_EMPLOYEE_PASSWORD || 'C@dejo2026';
const ROL_EMPLEADO_ID   = 24;   // rol "Empleado" sistema Recursos Humanos
const NOW             = new Date();
const AUD             = 'sync_empleados_to_rds.js';

const ts    = () => new Date().toTimeString().slice(0, 8);
const log   = s => console.log(`[${ts()}] ${s}`);
const clean = (s, max = 150) =>
  !s ? null : String(s).trim().replace(/\s+/g, ' ').slice(0, max) || null;

// Normaliza nombre de municipio para matching fuzzy (quita acentos, mayúsculas, puntuación)
function normMuni(s) {
  if (!s) return '';
  return String(s).toLowerCase()
    .normalize('NFD').replace(/[̀-ͯ]/g, '')
    .replace(/[^a-z0-9 ]/g, '')
    .trim().replace(/\s+/g, ' ');
}

// ── SQL Server: todos los empleados (activos e inactivos) ─────────────────────
const Q_EMPLEADOS = `
SELECT
  e.empCodigo       AS codigo,
  e.empNombres      AS nombres,
  e.empApellidos    AS apellidos,
  e.empEmail        AS email,
  c.crgCodigo       AS cargo_codigo,
  d.depCodigo       AS dep_codigo,
  CASE WHEN e.empActivo = 1 THEN 1 ELSE 0 END AS activo,
  CONVERT(date, e.empFechaIngreso)    AS fecha_ingreso,
  e.empSalarioMes                     AS salario_mes
FROM olComun.dbo.Empleados e WITH (NOLOCK)
INNER JOIN olComun.dbo.Cargos c WITH (NOLOCK) ON c.crgId = e.crgId
INNER JOIN olComun.dbo.Deptos d WITH (NOLOCK) ON d.depId = e.depId
WHERE e.empCodigo IS NOT NULL
ORDER BY e.empCodigo
`;

// ── SQL Server: cargos (solo los usados por algún empleado) ───────────────────
const Q_CARGOS = `
SELECT DISTINCT
  c.crgCodigo AS codigo,
  c.crgNombre AS nombre
FROM olComun.dbo.Cargos c WITH (NOLOCK)
INNER JOIN olComun.dbo.Empleados e WITH (NOLOCK) ON e.crgId = c.crgId
WHERE c.crgCodigo IS NOT NULL
ORDER BY c.crgCodigo
`;

// ── SQL Server: datos completos de expediente (solo activos) ──────────────────
const Q_EXPEDIENTE = `
SELECT
  e.empCodigo,
  -- Datos personales base
  e.empFechaNacimiento,
  e.empSexo,
  e.empEstadoCivil,
  e.empTipoSangre,
  e.empLugarNacimiento,
  e.empProfesionDUI,
  e.empNivelAcademico,
  -- Datos personales extendidos
  e.empNomPadre, e.empNomMadre, e.empNomConyugePareja,
  e.empEstaturaMts, e.empPesoLbs,
  e.empSenalesEspeciales,
  e.empEsDiscapacitado, e.empDiscapacidad,
  e.empNumSeguroVida,
  e.empNumANSP, e.empFechaTituloANSP,
  -- Certificaciones
  e.empTieneConstanciaMedica, e.empFechaConstanciaMedica,
  e.empTieneConstanciaPsicologica, e.empFechaConstanciaPsicologica,
  e.empTienePruebaPoligrafo, e.empTienePruebaAlcohol, e.empCapacitadoAgnSeg,
  e.empFuePolicia, e.empNumEnInstPolicial, e.empFecRepPolicia,
  e.empTieneSolvenciaPolicia, e.empFechaSolvenciaPolicial,
  e.empTieneConstAntecPenales, e.empFechaAntecedentesPenales,
  e.empCetificadoEstudioEsOriginal,
  -- Documentos: licencia conducir / portación arma
  e.empNumLicenciaConducir, e.empFechaVencLicenciaConducir,
  e.empNumLicPortacionArma, e.empFecVencLicPortacionArma,
  -- Contactos
  e.empCelular,
  e.empTelCasa,
  e.empNomAvisarA,
  e.empTelAvisarA,
  -- Banco
  e.empNumCuentaBco,
  e.bcoId,
  -- Documentos base
  e.empISSS,
  e.empNumIPR,
  e.empNIT,
  e.iprId,
  ipr.iprNombreAbr,
  e.empDUI,
  e.empDuiFechaExpedicion,
  e.empDuiFechaExpiracion,
  e.muniIdDuiExpedicion,
  mExp.muniNombre        AS duiMuni,
  deExp.dptoNombre       AS duiDpto,
  deExp.dptoCodGobierno  AS duiDptoCod,
  -- Residencia
  mRes.muniNombre        AS resMuni,
  deRes.dptoNombre       AS resDpto,
  deRes.dptoCodGobierno  AS resDptoCod,
  e.empDireccion
FROM olComun.dbo.Empleados e WITH (NOLOCK)
LEFT JOIN olComun.dbo.InstPrevisional  ipr   WITH (NOLOCK) ON ipr.iprId   = e.iprId
LEFT JOIN olComun.dbo.MuniCondados     mExp  WITH (NOLOCK) ON mExp.muniId  = e.muniIdDuiExpedicion
LEFT JOIN olComun.dbo.DeptosEstados    deExp WITH (NOLOCK) ON deExp.dptoId = mExp.dptoId
LEFT JOIN olComun.dbo.MuniCondados     mRes  WITH (NOLOCK) ON mRes.muniId  = e.muniIdResidencia
LEFT JOIN olComun.dbo.DeptosEstados    deRes WITH (NOLOCK) ON deRes.dptoId = mRes.dptoId
WHERE e.empActivo = 1
  AND e.empCodigo IS NOT NULL
`;

// ─────────────────────────────────────────────────────────────────────────────
// FASE 3: Crear cuentas de usuario para empleados activos sin cuenta
// ─────────────────────────────────────────────────────────────────────────────
async function crearCuentasEmpleados(pg) {
  log('\n=== FASE 3: CUENTAS DE USUARIO ===');

  // Solo empleados activos de Brilo (sync_excluido = false) sin cuenta y con email
  const { rows: sinCuenta } = await pg.query(`
    SELECT e.id, e.nombres, e.apellidos, e.email, e.sucursal_id
    FROM empleados e
    WHERE e.activo = true
      AND e.sync_excluido = false
      AND e.user_id IS NULL
      AND e.email IS NOT NULL
      AND e.email <> ''
    ORDER BY e.id
  `);

  log(`Empleados activos sin cuenta (con email): ${sinCuenta.length}`);
  if (sinCuenta.length === 0) {
    log('Nada que crear.');
    return;
  }

  if (DRY_RUN) {
    for (const e of sinCuenta) {
      const nombre = `${e.nombres} ${e.apellidos}`.trim();
      log(`  [dry-run] Crearía cuenta para ${nombre} <${e.email}>`);
    }
    log('[DRY RUN — no se creó ninguna cuenta]');
    return;
  }

  const passwordHash = await bcrypt.hash(DEFAULT_PASSWORD, 12);
  const ahora = NOW.toISOString();
  let creadas = 0, omitidas = 0;

  for (const emp of sinCuenta) {
    const email  = emp.email.trim().toLowerCase();
    const nombre = `${emp.nombres || ''} ${emp.apellidos || ''}`.trim() || email;

    // Verificar que el email no exista ya en users
    const { rows: existe } = await pg.query(
      `SELECT id FROM users WHERE LOWER(email) = $1 LIMIT 1`, [email]
    );

    if (existe.length > 0) {
      const userId = existe[0].id;
      // Verificar que ese user no esté ya vinculado a otro empleado
      const { rows: yaVinculado } = await pg.query(
        `SELECT id FROM empleados WHERE user_id = $1 AND id <> $2 LIMIT 1`, [userId, emp.id]
      );
      if (yaVinculado.length > 0) {
        log(`  ⚠ Omitido (email duplicado): ${nombre} <${email}> — user_id=${userId} ya vinculado a otro empleado`);
        omitidas++;
        continue;
      }
      await pg.query(`UPDATE empleados SET user_id = $1, updated_at = $2 WHERE id = $3`,
        [userId, ahora, emp.id]);
      log(`  Vinculado (email ya existía): ${nombre} <${email}> → user_id=${userId}`);
      omitidas++;
      continue;
    }

    try {
      // 1. Crear usuario
      const { rows: [newUser] } = await pg.query(
        `INSERT INTO users (name, email, password, activo, force_password_change, sucursal_id, aud_usuario, created_at, updated_at)
         VALUES ($1, $2, $3, true, true, $4, 'sync_empleados', $5, $5)
         RETURNING id`,
        [nombre, email, passwordHash, emp.sucursal_id, ahora]
      );
      const userId = newUser.id;

      // 2. Asignar rol Empleado (sistema Recursos Humanos)
      await pg.query(
        `INSERT INTO role_user (user_id, role_id, created_at, updated_at)
         VALUES ($1, $2, $3, $3)
         ON CONFLICT DO NOTHING`,
        [userId, ROL_EMPLEADO_ID, ahora]
      );

      // 3. Vincular empleado → usuario
      await pg.query(`UPDATE empleados SET user_id = $1, updated_at = $2 WHERE id = $3`,
        [userId, ahora, emp.id]);

      log(`  ✓ Cuenta creada: ${nombre} <${email}> → user_id=${userId}`);
      enviarBienvenida(email, nombre);
      creadas++;
    } catch (e) {
      log(`  ✗ Error al crear cuenta para ${nombre} <${email}>: ${e.message}`);
      await dbLog.error('crearCuentasEmpleados', e, { nombre, email });
    }
  }

  log(`Cuentas creadas : ${creadas}`);
  log(`Vinculadas (email ya existía): ${omitidas}`);
}

// ─────────────────────────────────────────────────────────────────────────────
async function syncExpedientes(mssqlPool, pg, pgRrhh, codigoToId) {
  log('\n=== FASE 2: EXPEDIENTE ===');

  // 1. Catálogos geográficos de core_db (dptoCodGobierno "06" → geo_departamentos.id)
  log('Cargando catálogos geográficos...');
  const [geoDeptos, geoMunis, geoDists] = await Promise.all([
    pg.query('SELECT id, codigo FROM geo_departamentos'),
    pg.query('SELECT id, departamento_id, distrito_id, nombre FROM geo_municipios'),
    pg.query('SELECT id, departamento_id, nombre FROM geo_distritos'),
  ]);
  const geoDeptoByCod = Object.fromEntries(geoDeptos.rows.map(d => [d.codigo, Number(d.id)]));

  // Municipio: normMuni(nombre)+':'+departamento_id → {id, distrito_id}
  const geoMuniByKey = {};
  for (const m of geoMunis.rows) {
    geoMuniByKey[`${normMuni(m.nombre)}:${m.departamento_id}`] = {
      id: Number(m.id), distrito_id: m.distrito_id ? Number(m.distrito_id) : null,
    };
  }

  // Distrito (fallback): normMuni(nombre)+':'+departamento_id → distrito_id
  // Brilo usa nombres de distrito como "San Salvador Centro" como nivel de "municipio"
  const geoDistByKey = {};
  for (const d of geoDists.rows) {
    geoDistByKey[`${normMuni(d.nombre)}:${Number(d.departamento_id)}`] = Number(d.id);
  }

  function resolveGeo(muniNombre, dptoCod) {
    const deptoId = geoDeptoByCod[dptoCod] ?? null;
    if (!deptoId || !muniNombre) return { deptoId, muniId: null, distId: null };
    const key = `${normMuni(muniNombre)}:${deptoId}`;

    // 1. Municipio exacto
    const muniHit = geoMuniByKey[key];
    if (muniHit) return { deptoId, muniId: muniHit.id, distId: muniHit.distrito_id };

    // 2. Brilo usa nombre de distrito como municipio (ej. "San Salvador Centro")
    const distId = geoDistByKey[key] ?? null;
    if (distId) {
      // Intentar municipio "principal" del distrito quitando sufijo de orientación.
      // Ej: "San Salvador Centro" → "san salvador" → municipio San Salvador (id=110).
      const stripped = normMuni(muniNombre).replace(/\s+(norte|sur|este|oeste|centro|occidente|oriente)$/, '');
      const mainMuni = geoMuniByKey[`${stripped}:${deptoId}`];
      return { deptoId, muniId: mainMuni?.id ?? null, distId };
    }

    return { deptoId, muniId: null, distId: null };
  }

  // 2. Espejear TODOS los empleados de core_db → rrhh_db antes de tocar expedientes
  // Necesario porque rrhh_db.empleados es un espejo nuevo; empleados creados antes
  // de esta funcionalidad no existen allí y los FK de expediente_* explotan.
  log('Sincronizando espejo de empleados (core_db → rrhh_db)...');
  const { rows: todosEmps } = await pg.query(`
    SELECT id, codigo, nombres, apellidos, email, cargo_id, sucursal_id,
           activo, aud_usuario, created_at, updated_at, fecha_ingreso, salario_base
    FROM empleados
  `);
  let espejoOk = 0;
  for (const e of todosEmps) {
    await pgRrhh.query(`
      INSERT INTO empleados
        (id, codigo, nombres, apellidos, email, cargo_id, sucursal_id, activo,
         aud_usuario, created_at, updated_at, fecha_ingreso, salario_base, sync_excluido)
      VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,$11,$12,$13,false)
      ON CONFLICT (codigo) DO UPDATE SET
        nombres=EXCLUDED.nombres, apellidos=EXCLUDED.apellidos,
        email=EXCLUDED.email, activo=EXCLUDED.activo,
        cargo_id=EXCLUDED.cargo_id, sucursal_id=EXCLUDED.sucursal_id,
        fecha_ingreso=EXCLUDED.fecha_ingreso, salario_base=EXCLUDED.salario_base,
        updated_at=EXCLUDED.updated_at
    `, [e.id, e.codigo, e.nombres, e.apellidos, e.email ?? null,
        e.cargo_id ?? null, e.sucursal_id ?? null, e.activo,
        e.aud_usuario, e.created_at, e.updated_at, e.fecha_ingreso ?? null,
        e.salario_base ?? null]);
    espejoOk++;
  }
  log(`Espejo rrhh_db.empleados: ${espejoOk} upserted\n`);

  // Reconstruir mapa codigo→id usando los ids de rrhh_db (pueden diferir de pgsql si había duplicados)
  const { rows: rrhhIdRows } = await pgRrhh.query(
    'SELECT id, codigo FROM empleados WHERE activo = true AND codigo IS NOT NULL'
  );
  const codigoToRrhhId = Object.fromEntries(rrhhIdRows.map(r => [String(r.codigo).trim(), Number(r.id)]));

  // 3. Consultar Brilo
  log('Consultando Brilo (expediente)...');
  const { recordset: briloEmps } = await mssqlPool.request().query(Q_EXPEDIENTE);
  log(`Empleados activos en Brilo: ${briloEmps.length}`);

  // 3. Limpiar duplicados exactos generados por runs anteriores
  if (!DRY_RUN) {
    // Direcciones: conserva el registro más antiguo (menor id) por (empleado_id, tipo, texto)
    const dupDir = await pgRrhh.query(`
      DELETE FROM expediente_direcciones
      WHERE id NOT IN (
        SELECT MIN(id) FROM expediente_direcciones
        GROUP BY empleado_id, tipo, LOWER(TRIM(COALESCE(direccion, '')))
      )
    `);
    if (dupDir.rowCount > 0) log(`  Direcciones duplicadas eliminadas: ${dupDir.rowCount}`);

    // Contactos: conserva el registro más antiguo por (empleado_id, valor normalizado)
    const dupCont = await pgRrhh.query(`
      DELETE FROM expediente_contactos
      WHERE id NOT IN (
        SELECT MIN(id) FROM expediente_contactos
        GROUP BY empleado_id, LOWER(TRIM(COALESCE(valor, '')))
      )
    `);
    if (dupCont.rowCount > 0) log(`  Contactos duplicados eliminados: ${dupCont.rowCount}`);
  }

  // 4. Cargar estado actual de rrhh_db (tras cleanup)
  const [dpRows, docsRows, contRows, bancoRows, dirRows, certRows] = await Promise.all([
    pgRrhh.query('SELECT empleado_id, fecha_nacimiento, genero, estado_civil, lugar_nacimiento, grupo_sanguineo, profesion, domicilio, nacionalidad, nombre_padre, nombre_madre, nombre_conyuge, estatura_mts, peso_lbs, senales_especiales, es_discapacitado, tipo_discapacidad, num_seguro_vida, num_ansp, fecha_titulo_ansp, nivel_academico FROM expediente_datos_personales'),
    pgRrhh.query('SELECT id, empleado_id, tipo, numero, lugar_exp_texto, lugar_exp_municipio_id, fecha_emision, fecha_vencimiento FROM expediente_documentos'),
    pgRrhh.query('SELECT empleado_id, tipo, valor, es_emergencia FROM expediente_contactos'),
    pgRrhh.query('SELECT empleado_id, numero_cuenta FROM expediente_cuentas_banco'),
    pgRrhh.query('SELECT id, empleado_id, municipio_id, distrito_id, departamento_id FROM expediente_direcciones'),
    pgRrhh.query('SELECT empleado_id FROM expediente_certificaciones'),
  ]);

  const dpMap = {};
  dpRows.rows.forEach(d => { dpMap[d.empleado_id] = d; });

  const docSet = new Set(docsRows.rows.map(d => `${d.empleado_id}:${d.tipo}`));
  const duiMap = {};
  docsRows.rows.filter(d => d.tipo === 'dui').forEach(d => {
    duiMap[d.empleado_id] = { id: d.id, lugar: d.lugar_exp_texto, muniId: d.lugar_exp_municipio_id, fecha: d.fecha_emision, venc: d.fecha_vencimiento };
  });

  const certSet = new Set(certRows.rows.map(r => Number(r.empleado_id)));

  // Dedup contactos por VALOR (no por tipo+valor): evita duplicar mismo número con distinto tipo
  // Todos los IDs normalizados a Number para que Set/Map funcionen con los bigint de empleados.id
  const contValSet = new Set(contRows.rows.map(c => `${c.empleado_id}:${(c.valor||'').trim()}`));
  const emergSet   = new Set(contRows.rows.filter(c => c.es_emergencia).map(c => Number(c.empleado_id)));

  const bancoSet = new Set(bancoRows.rows.map(b => `${b.empleado_id}:${(b.numero_cuenta||'').trim()}`));

  // Empleados con al menos una dirección (Number para comparar con empId que es Number)
  const tieneDir  = new Set(dirRows.rows.map(d => Number(d.empleado_id)));
  // Primer dirId por empleado sin geo IDs completos (municipio_id O distrito_id faltante)
  const dirSinGeo = new Map();
  for (const d of dirRows.rows) {
    const eid = Number(d.empleado_id);
    if ((!d.municipio_id || !d.distrito_id) && !dirSinGeo.has(eid)) dirSinGeo.set(eid, d.id);
  }

  let dpActualiz = 0, docsIns = 0, duiActualiz = 0, contIns = 0, bancoIns = 0, dirIns = 0, dirGeoActualiz = 0, certIns = 0, sinMatch = 0;

  const ahora = NOW.toISOString();

  for (const emp of briloEmps) {
    const codigo = String(emp.empCodigo || '').trim();
    const empId  = codigoToRrhhId[codigo];
    if (!empId) { sinMatch++; continue; }

    // ── Geo IDs para este empleado ─────────────────────────────────────────────
    const geoExp = resolveGeo(emp.duiMuni, emp.duiDptoCod);
    const geoRes = resolveGeo(emp.resMuni, emp.resDptoCod);

    // ── Datos personales ──────────────────────────────────────────────────────
    const dp = dpMap[empId];
    const fechaNac  = fmtDate(emp.empFechaNacimiento);
    const genero    = emp.empSexo === 'M' ? 'masculino' : emp.empSexo === 'F' ? 'femenino' : null;
    const estadoCiv = ESTADO_CIVIL[emp.empEstadoCivil] ?? null;
    const lugarNac  = clean(emp.empLugarNacimiento, 200);
    const grupoSang = clean(emp.empTipoSangre, 10);
    const profesion = clean(emp.empProfesionDUI, 150);
    const domBrilo  = [emp.resMuni, emp.resDpto].filter(Boolean).join(', ') || null;
    // Extendidos
    const nomPadre  = clean(emp.empNomPadre, 150);
    const nomMadre  = clean(emp.empNomMadre, 150);
    const nomConyug = clean(emp.empNomConyugePareja, 150);
    const estatura  = emp.empEstaturaMts != null ? parseFloat(emp.empEstaturaMts) : null;
    const peso      = emp.empPesoLbs     != null ? parseFloat(emp.empPesoLbs)     : null;
    const senales   = clean(emp.empSenalesEspeciales, 500);
    const disca     = bool(emp.empEsDiscapacitado);
    const tDiscap   = clean(emp.empDiscapacidad, 150);
    const segVida   = clean(emp.empNumSeguroVida, 50);
    const anspNum   = clean(emp.empNumANSP, 50);
    const fAnsp     = fmtDate(emp.empFechaTituloANSP);
    const nivelAcad = mapNivelAcademico(emp.empNivelAcademico);

    if (!dp) {
      // No existe fila → INSERT con todo lo que traiga Brilo
      if (!DRY_RUN) await pgRrhh.query(
        `INSERT INTO expediente_datos_personales
           (empleado_id, fecha_nacimiento, genero, estado_civil, lugar_nacimiento,
            grupo_sanguineo, profesion, domicilio, nacionalidad,
            nombre_padre, nombre_madre, nombre_conyuge,
            estatura_mts, peso_lbs, senales_especiales,
            es_discapacitado, tipo_discapacidad, num_seguro_vida,
            num_ansp, fecha_titulo_ansp, nivel_academico,
            created_at, updated_at)
         VALUES ($1,$2,$3,$4,$5,$6,$7,$8,'salvadoreña',$9,$10,$11,$12,$13,$14,$15,$16,$17,$18,$19,$20,$21,$21)
         ON CONFLICT (empleado_id) DO NOTHING`,
        [empId, fechaNac || null, genero, estadoCiv, lugarNac,
         grupoSang, profesion, domBrilo,
         nomPadre, nomMadre, nomConyug,
         estatura, peso, senales,
         disca, tDiscap, segVida,
         anspNum, fAnsp, nivelAcad, ahora]
      );
      dpActualiz++;
    } else {
      // Ya existe → solo rellenar campos vacíos (fill-only)
      const updates = {};
      if (fechaNac  && !dp.fecha_nacimiento)         updates.fecha_nacimiento = fechaNac;
      if (genero    && !dp.genero?.trim())            updates.genero = genero;
      if (estadoCiv && !dp.estado_civil?.trim())      updates.estado_civil = estadoCiv;
      if (lugarNac  && !dp.lugar_nacimiento?.trim())  updates.lugar_nacimiento = lugarNac;
      if (grupoSang && !dp.grupo_sanguineo?.trim())   updates.grupo_sanguineo = grupoSang;
      if (profesion && !dp.profesion?.trim())         updates.profesion = profesion;
      if (domBrilo  && !dp.domicilio?.trim())         updates.domicilio = domBrilo;
      if (!dp.nacionalidad?.trim())                   updates.nacionalidad = 'salvadoreña';
      if (nomPadre  && !dp.nombre_padre?.trim())      updates.nombre_padre = nomPadre;
      if (nomMadre  && !dp.nombre_madre?.trim())      updates.nombre_madre = nomMadre;
      if (nomConyug && !dp.nombre_conyuge?.trim())    updates.nombre_conyuge = nomConyug;
      if (estatura  != null && dp.estatura_mts == null) updates.estatura_mts = estatura;
      if (peso      != null && dp.peso_lbs     == null) updates.peso_lbs = peso;
      if (senales   && !dp.senales_especiales?.trim()) updates.senales_especiales = senales;
      if (disca     != null && dp.es_discapacitado == null) updates.es_discapacitado = disca;
      if (tDiscap   && !dp.tipo_discapacidad?.trim()) updates.tipo_discapacidad = tDiscap;
      if (segVida   && !dp.num_seguro_vida?.trim())   updates.num_seguro_vida = segVida;
      if (anspNum   && !dp.num_ansp?.trim())          updates.num_ansp = anspNum;
      if (fAnsp     && !dp.fecha_titulo_ansp)         updates.fecha_titulo_ansp = fAnsp;
      if (nivelAcad && !dp.nivel_academico?.trim())   updates.nivel_academico = nivelAcad;

      if (Object.keys(updates).length) {
        const setCols = Object.keys(updates);
        const vals    = Object.values(updates);
        vals.push(ahora, empId);
        const setClause = setCols.map((c, i) => `${c} = $${i + 1}`).join(', ');
        if (!DRY_RUN) await pgRrhh.query(
          `UPDATE expediente_datos_personales SET ${setClause}, updated_at = $${vals.length - 1} WHERE empleado_id = $${vals.length}`,
          vals
        );
        dpActualiz++;
      }
    }

    // ── Certificaciones (fill-only: solo inserta si no existe fila) ───────────
    if (!certSet.has(empId)) {
      const certData = {
        constancia_medica:            bool(emp.empTieneConstanciaMedica),
        fecha_constancia_medica:      fmtDate(emp.empFechaConstanciaMedica),
        constancia_psicologica:       bool(emp.empTieneConstanciaPsicologica),
        fecha_constancia_psicologica: fmtDate(emp.empFechaConstanciaPsicologica),
        prueba_poligrafo:             bool(emp.empTienePruebaPoligrafo),
        prueba_alcohol:               bool(emp.empTienePruebaAlcohol),
        capacitado_seg:               bool(emp.empCapacitadoAgnSeg),
        fue_policia:                  bool(emp.empFuePolicia),
        num_en_inst_policial:         clean(emp.empNumEnInstPolicial, 100),
        fecha_rep_policia:            fmtDate(emp.empFecRepPolicia),
        solvencia_policial:           bool(emp.empTieneSolvenciaPolicia),
        fecha_solvencia_policial:     fmtDate(emp.empFechaSolvenciaPolicial),
        antecedentes_penales:         bool(emp.empTieneConstAntecPenales),
        fecha_antecedentes_penales:   fmtDate(emp.empFechaAntecedentesPenales),
        certificado_estudio_original: bool(emp.empCetificadoEstudioEsOriginal),
      };
      const tieneDatos = Object.values(certData).some(v => v != null);
      if (tieneDatos) {
        if (!DRY_RUN) {
          const nonNull = Object.entries(certData).filter(([, v]) => v != null);
          const cols    = ['empleado_id', ...nonNull.map(([k]) => k), 'aud_usuario', 'created_at', 'updated_at'];
          const vals    = [empId, ...nonNull.map(([, v]) => v), 'sync:brilo', ahora, ahora];
          const phs     = vals.map((_, i) => `$${i + 1}`).join(', ');
          await pgRrhh.query(
            `INSERT INTO expediente_certificaciones (${cols.join(', ')}) VALUES (${phs})
             ON CONFLICT (empleado_id) DO NOTHING`,
            vals
          );
          certSet.add(empId);
        }
        certIns++;
      }
    }

    // ── Documentos: ISSS ──────────────────────────────────────────────────────
    if (emp.empISSS?.trim() && !docSet.has(`${empId}:isss`)) {
      if (!DRY_RUN) await pgRrhh.query(
        `INSERT INTO expediente_documentos (empleado_id, tipo, numero, notas, created_at, updated_at)
         VALUES ($1, 'isss', $2, 'sync:brilo', $3, $3)`,
        [empId, emp.empISSS.trim(), ahora]
      );
      docSet.add(`${empId}:isss`);
      docsIns++;
    }

    // ── Documentos: AFP ───────────────────────────────────────────────────────
    if (emp.empNumIPR?.trim() && !docSet.has(`${empId}:afp`)) {
      const afpNombre = emp.iprNombreAbr || AFP_NAMES[emp.iprId] || 'AFP';
      if (!DRY_RUN) await pgRrhh.query(
        `INSERT INTO expediente_documentos (empleado_id, tipo, numero, entidad_emisora, notas, created_at, updated_at)
         VALUES ($1, 'afp', $2, $3, 'sync:brilo', $4, $4)`,
        [empId, emp.empNumIPR.trim(), afpNombre, ahora]
      );
      docSet.add(`${empId}:afp`);
      docsIns++;
    }

    // ── Documentos: NIT ───────────────────────────────────────────────────────
    if (emp.empNIT?.trim() && !docSet.has(`${empId}:nit`)) {
      if (!DRY_RUN) await pgRrhh.query(
        `INSERT INTO expediente_documentos (empleado_id, tipo, numero, notas, created_at, updated_at)
         VALUES ($1, 'nit', $2, 'sync:brilo', $3, $3)`,
        [empId, emp.empNIT.trim(), ahora]
      );
      docSet.add(`${empId}:nit`);
      docsIns++;
    }

    // ── Documentos: DUI (lugar, fecha, vencimiento, municipio_id) ─────────────
    if (duiMap[empId]) {
      const dui        = duiMap[empId];
      const lugarBrilo = [emp.duiMuni, emp.duiDpto].filter(Boolean).join(', ') || null;
      const fechaExp   = fmtDate(emp.empDuiFechaExpedicion);
      const fechaVenc  = fmtDate(emp.empDuiFechaExpiracion);

      const needsLugar = lugarBrilo  && !dui.lugar?.trim();
      const needsFecha = fechaExp    && !dui.fecha;
      const needsVenc  = fechaVenc   && !dui.venc;
      const needsMuni  = geoExp.muniId && !dui.muniId;

      if (needsLugar || needsFecha || needsVenc || needsMuni) {
        if (!DRY_RUN) await pgRrhh.query(
          `UPDATE expediente_documentos
           SET lugar_exp_texto       = COALESCE(NULLIF(lugar_exp_texto,''), $1),
               lugar_exp_municipio_id = COALESCE(lugar_exp_municipio_id, $2),
               fecha_emision         = COALESCE(fecha_emision, $3),
               fecha_vencimiento     = COALESCE(fecha_vencimiento, $4),
               updated_at            = $5
           WHERE id = $6`,
          [lugarBrilo, geoExp.muniId, fechaExp, fechaVenc, ahora, dui.id]
        );
        duiActualiz++;
      }
    }

    // ── Documentos: licencia de conducir ─────────────────────────────────────
    const numLic  = clean(emp.empNumLicenciaConducir, 50);
    if (numLic && !docSet.has(`${empId}:licencia_conducir`)) {
      if (!DRY_RUN) await pgRrhh.query(
        `INSERT INTO expediente_documentos (empleado_id, tipo, numero, fecha_vencimiento, notas, created_at, updated_at)
         VALUES ($1, 'licencia_conducir', $2, $3, 'sync:brilo', $4, $4)`,
        [empId, numLic, fmtDate(emp.empFechaVencLicenciaConducir), ahora]
      );
      docSet.add(`${empId}:licencia_conducir`);
      docsIns++;
    }

    // ── Documentos: portación de arma ─────────────────────────────────────────
    const numArma = clean(emp.empNumLicPortacionArma, 50);
    if (numArma && !docSet.has(`${empId}:portacion_arma`)) {
      if (!DRY_RUN) await pgRrhh.query(
        `INSERT INTO expediente_documentos (empleado_id, tipo, numero, fecha_vencimiento, notas, created_at, updated_at)
         VALUES ($1, 'portacion_arma', $2, $3, 'sync:brilo', $4, $4)`,
        [empId, numArma, fmtDate(emp.empFecVencLicPortacionArma), ahora]
      );
      docSet.add(`${empId}:portacion_arma`);
      docsIns++;
    }

    // ── Contactos: celular (dedup por valor, no por tipo+valor) ───────────────
    const celular = clean(emp.empCelular, 30);
    if (celular && !contValSet.has(`${empId}:${celular}`)) {
      if (!DRY_RUN) await pgRrhh.query(
        `INSERT INTO expediente_contactos (empleado_id, tipo, etiqueta, valor, es_emergencia, orden, created_at, updated_at)
         VALUES ($1, 'celular', 'Celular', $2, false, 1, $3, $3)`,
        [empId, celular, ahora]
      );
      contValSet.add(`${empId}:${celular}`);
      contIns++;
    }

    // ── Contactos: teléfono casa (solo si valor distinto al celular) ──────────
    const telCasa = clean(emp.empTelCasa, 30);
    if (telCasa && !contValSet.has(`${empId}:${telCasa}`)) {
      if (!DRY_RUN) await pgRrhh.query(
        `INSERT INTO expediente_contactos (empleado_id, tipo, etiqueta, valor, es_emergencia, orden, created_at, updated_at)
         VALUES ($1, 'telefono', 'Casa', $2, false, 2, $3, $3)`,
        [empId, telCasa, ahora]
      );
      contValSet.add(`${empId}:${telCasa}`);
      contIns++;
    }

    // ── Contactos: emergencia ─────────────────────────────────────────────────
    const nomEmerg = clean(emp.empNomAvisarA, 150);
    const telEmerg = clean(emp.empTelAvisarA, 30);
    if (nomEmerg && telEmerg && !emergSet.has(empId) && !contValSet.has(`${empId}:${telEmerg}`)) {
      if (!DRY_RUN) await pgRrhh.query(
        `INSERT INTO expediente_contactos (empleado_id, tipo, etiqueta, valor, nombre_contacto, es_emergencia, orden, created_at, updated_at)
         VALUES ($1, 'telefono', 'Emergencia', $2, $3, true, 10, $4, $4)`,
        [empId, telEmerg, nomEmerg, ahora]
      );
      emergSet.add(empId);
      contValSet.add(`${empId}:${telEmerg}`);
      contIns++;
    }

    // ── Cuenta bancaria ───────────────────────────────────────────────────────
    const numCuenta = clean(emp.empNumCuentaBco, 50);
    if (numCuenta && numCuenta.toUpperCase() !== 'CHEQUE'
        && emp.bcoId && !bancoSet.has(`${empId}:${numCuenta}`)) {
      const bancoNombre = BANCO_NAMES[emp.bcoId] || `BANCO ${emp.bcoId}`;
      if (!DRY_RUN) await pgRrhh.query(
        `INSERT INTO expediente_cuentas_banco (empleado_id, banco, tipo_cuenta, numero_cuenta, es_principal, aud_usuario, created_at, updated_at)
         VALUES ($1, $2, 'ahorros', $3, true, 'sync:brilo', $4, $4)`,
        [empId, bancoNombre, numCuenta, ahora]
      );
      bancoSet.add(`${empId}:${numCuenta}`);
      bancoIns++;
    }

    // ── Dirección de residencia ───────────────────────────────────────────────
    const calle = clean(emp.empDireccion, 300) || domBrilo;

    if (!tieneDir.has(empId) && calle) {
      // No tiene ninguna dirección → insertar con IDs geo
      if (!DRY_RUN) await pgRrhh.query(
        `INSERT INTO expediente_direcciones
           (empleado_id, tipo, direccion, municipio, departamento_geo,
            departamento_id, distrito_id, municipio_id, es_principal, created_at, updated_at)
         VALUES ($1, 'residencia', $2, $3, $4, $5, $6, $7, true, $8, $8)`,
        [empId, calle, emp.resMuni || '', emp.resDpto || '',
         geoRes.deptoId, geoRes.distId, geoRes.muniId, ahora]
      );
      tieneDir.add(empId);
      dirIns++;
    } else if (tieneDir.has(empId) && dirSinGeo.has(empId) && geoRes.deptoId) {
      // Ya tiene dirección pero le faltan los IDs geo → actualizar
      if (!DRY_RUN) await pgRrhh.query(
        `UPDATE expediente_direcciones
         SET departamento_id = COALESCE(departamento_id, $1),
             distrito_id     = COALESCE(distrito_id, $2),
             municipio_id    = COALESCE(municipio_id, $3),
             updated_at      = $4
         WHERE id = $5`,
        [geoRes.deptoId, geoRes.distId, geoRes.muniId, ahora, dirSinGeo.get(empId)]
      );
      dirSinGeo.delete(empId);
      dirGeoActualiz++;
    }
  }

  // ── Experiencia laboral Cadejo ──────────────────────────────────────────────
  // Garantizar que todos los empleados activos tengan su registro Cadejo en rrhh_db.
  log('\nSincronizando experiencia laboral Cadejo...');
  const { rows: coreEmpsExp } = await pg.query(`
    SELECT e.id, e.fecha_ingreso, c.nombre AS cargo
    FROM empleados e
    LEFT JOIN cargos c ON c.id = e.cargo_id
    WHERE e.activo = true AND e.fecha_ingreso IS NOT NULL
  `);
  let existCadejo = [];
  try {
    const { rows } = await pgRrhh.query(`
      SELECT id, empleado_id, cargo, fecha_inicio, es_cadejo
      FROM expediente_experiencia_laboral
      WHERE es_cadejo = true OR empresa ILIKE '%cadejo brewing%'
    `);
    existCadejo = rows;
  } catch {
    const { rows } = await pgRrhh.query(`
      SELECT id, empleado_id, cargo, fecha_inicio
      FROM expediente_experiencia_laboral
      WHERE empresa ILIKE '%cadejo brewing%'
    `);
    existCadejo = rows.map(r => ({ ...r, es_cadejo: true }));
  }
  const cadjoPorEmpId = Object.fromEntries(existCadejo.map(r => [r.empleado_id, r]));
  let expIns = 0, expUpd = 0;
  if (!DRY_RUN) {
    await pgRrhh.query(`
      ALTER TABLE expediente_experiencia_laboral
        ADD COLUMN IF NOT EXISTS es_cadejo BOOLEAN NOT NULL DEFAULT false
    `);
  }
  for (const emp of coreEmpsExp) {
    const cargo    = (emp.cargo || 'Colaborador').substring(0, 150);
    const fechaIng = emp.fecha_ingreso ? new Date(emp.fecha_ingreso).toISOString().slice(0,10) : null;
    const existing = cadjoPorEmpId[emp.id];
    if (!existing) {
      if (!DRY_RUN) await pgRrhh.query(
        `INSERT INTO expediente_experiencia_laboral
           (empleado_id, empresa, cargo, fecha_inicio, es_actual, pais, es_cadejo, created_at, updated_at)
         VALUES ($1, 'Cadejo Brewing Company', $2, $3, true, 'El Salvador', true, $4, $4)
         ON CONFLICT DO NOTHING`,
        [emp.id, cargo, fechaIng, NOW]
      );
      expIns++;
    } else if (!existing.es_cadejo || existing.cargo !== cargo) {
      if (!DRY_RUN) await pgRrhh.query(
        `UPDATE expediente_experiencia_laboral
            SET cargo = $1, es_cadejo = true, updated_at = $2
          WHERE id = $3`,
        [cargo, NOW, existing.id]
      );
      expUpd++;
    }
  }
  log(`Experiencia Cadejo insertadas   : ${expIns}`);
  log(`Experiencia Cadejo actualizadas : ${expUpd}`);

  log(`Datos personales actualizados   : ${dpActualiz}`);
  log(`Certificaciones insertadas      : ${certIns}`);
  log(`Documentos insertados           : ${docsIns}`);
  log(`DUI lugar/fecha/id actualizados : ${duiActualiz}`);
  log(`Contactos insertados            : ${contIns}`);
  log(`Cuentas bancarias insertadas    : ${bancoIns}`);
  log(`Direcciones creadas             : ${dirIns}`);
  log(`Direcciones geo actualizadas    : ${dirGeoActualiz}`);
  log(`Sin match en core_db            : ${sinMatch}`);
  if (DRY_RUN) log('[DRY RUN — no se escribió nada en expediente]');
}

// ─────────────────────────────────────────────────────────────────────────────
async function run() {
  if (DRY_RUN) log('=== MODO DRY-RUN: sin cambios en BD ===');

  log('Conectando a SQL Server...');
  const mssqlPool = await sql.connect(MSSQL_CFG);
  log('SQL Server OK.');

  log('Conectando a PostgreSQL RDS (core_db)...');
  let pg;
  for (let attempt = 1; attempt <= 8; attempt++) {
    const p = new Pool(PG_CFG);
    try {
      await p.query('SELECT 1');
      pg = p;
      log('PostgreSQL core_db OK.');
      break;
    } catch (e) {
      await p.end().catch(() => {});
      if (attempt === 8) throw new Error(`PG no disponible tras 8 intentos: ${e.message}`);
      log(`  PG intento ${attempt} fallido — reintentando en 10s...`);
      await new Promise(r => setTimeout(r, 10000));
    }
  }

  log('Conectando a PostgreSQL RDS (rrhh_db)...');
  const pgRrhh = new Pool(PG_RRHH_CFG);
  await pgRrhh.query('SELECT 1');
  log('PostgreSQL rrhh_db OK.\n');

  try {
    // ── FASE 1: CARGOS ────────────────────────────────────────────────────────
    log('=== FASE 1A: CARGOS ===');
    const cargosRows = (await mssqlPool.request().query(Q_CARGOS)).recordset;
    log(`SQL Server: ${cargosRows.length} cargos`);

    if (!DRY_RUN && cargosRows.length) {
      for (let i = 0; i < cargosRows.length; i += BATCH) {
        const batch = cargosRows.slice(i, i + BATCH);
        const params = [];
        const rowParts = batch.map(r => {
          params.push(clean(r.codigo, 30), clean(r.nombre, 120), true, AUD, NOW, NOW);
          const n = params.length;
          return `($${n-5},$${n-4},$${n-3},$${n-2},$${n-1},$${n})`;
        });
        await pg.query(
          `INSERT INTO cargos (codigo, nombre, activo, aud_usuario, created_at, updated_at)
           VALUES ${rowParts.join(',')}
           ON CONFLICT (codigo) DO UPDATE SET nombre = EXCLUDED.nombre, updated_at = EXCLUDED.updated_at`,
          params
        );
      }
      await pg.query(`SELECT setval('cargos_id_seq', (SELECT COALESCE(MAX(id), 1) FROM cargos))`);
      log(`Cargos upsertados: ${cargosRows.length}\n`);
    } else {
      log(`(dry-run) Se procesarían ${cargosRows.length} cargos\n`);
    }

    // ── FASE 1: EMPLEADOS ─────────────────────────────────────────────────────
    log('=== FASE 1B: EMPLEADOS ===');

    const [sucRes, cargoRes] = await Promise.all([
      pg.query('SELECT id, codigo FROM sucursales'),
      pg.query('SELECT id, codigo FROM cargos'),
    ]);
    const sucByCode   = Object.fromEntries(sucRes.rows.map(r => [r.codigo, r.id]));
    const cargoByCode = Object.fromEntries(cargoRes.rows.map(r => [r.codigo, r.id]));
    log(`Sucursales en RDS: ${sucRes.rows.length}`);
    log(`Cargos en RDS:     ${cargoRes.rows.length}`);

    const existRes = await pg.query('SELECT codigo, sync_excluido, salario_manual, departamento_id FROM empleados');
    const existentes      = new Set(existRes.rows.map(r => r.codigo));
    const excluidos       = new Set(existRes.rows.filter(r => r.sync_excluido).map(r => r.codigo));
    const salarioManual   = new Set(existRes.rows.filter(r => r.salario_manual).map(r => r.codigo));
    const deptActual      = Object.fromEntries(
      existRes.rows.filter(r => r.departamento_id).map(r => [r.codigo, parseInt(r.departamento_id)])
    );
    log(`Empleados ya en RDS: ${existentes.size}\n`);

    const deptHierRes = await pg.query('SELECT id, parent_id FROM departamentos WHERE activo = true');
    const deptParentMap = {};
    for (const d of deptHierRes.rows)
      deptParentMap[parseInt(d.id)] = d.parent_id ? parseInt(d.parent_id) : null;

    function isChildDept(deptId, ancestorId) {
      if (!deptId || !ancestorId) return false;
      let cur = deptParentMap[deptId];
      while (cur) {
        if (cur === ancestorId) return true;
        cur = deptParentMap[cur];
      }
      return false;
    }

    const empRows = (await mssqlPool.request().query(Q_EMPLEADOS)).recordset;
    log(`SQL Server: ${empRows.length} empleados (activos + inactivos)`);

    const paraInsertar   = [];
    const paraActualizar = [];
    let sinDepMap = 0;

    for (const r of empRows) {
      const codigo         = clean(r.codigo, 20);
      const activo         = r.activo === 1 || r.activo === true;
      const departamentoId = DEP_DEPARTAMENTO_MAP[r.dep_codigo] ?? null;
      const sucCodigo      = DEP_SUCURSAL_MAP[r.dep_codigo] ?? null;
      const sucursalId     = sucCodigo ? (sucByCode[sucCodigo] ?? null) : null;

      if (existentes.has(codigo)) {
        if (excluidos.has(codigo)) continue;
        const fechaIngreso = fmtDate(r.fecha_ingreso);
        const cargoId      = cargoByCode[r.cargo_codigo] ?? null;
        // Si salario_manual=true, no pisamos el salario local con el de Brilo
        const salarioBase  = salarioManual.has(codigo)
          ? null
          : (r.salario_mes != null ? parseFloat(r.salario_mes) : null);
        const emailVal     = clean(r.email, 150);

        const curDept  = deptActual[codigo] ?? null;
        const deptFinal = (curDept && isChildDept(curDept, departamentoId))
          ? curDept : departamentoId;

        paraActualizar.push([deptFinal, sucursalId, fechaIngreso, cargoId, salarioBase, emailVal, codigo]);
      } else if (activo) {
        const cargoId = cargoByCode[r.cargo_codigo] ?? null;
        if (!sucCodigo) sinDepMap++;
        paraInsertar.push([
          codigo, clean(r.nombres, 100), clean(r.apellidos, 100), clean(r.email, 150),
          cargoId, sucursalId, departamentoId, activo,
          fmtDate(r.fecha_ingreso), r.salario_mes != null ? parseFloat(r.salario_mes) : null,
          AUD, NOW, NOW,
        ]);
      }
    }

    log(`  Para insertar (nuevos):          ${paraInsertar.length}`);
    log(`  Para actualizar (existentes):    ${paraActualizar.length}`);
    if (excluidos.size) log(`  Excluidos del sync (duplicados):  ${excluidos.size}`);
    if (sinDepMap) log(`  AVISO: ${sinDepMap} nuevos sin mapeo de sucursal`);

    if (!DRY_RUN) {
      if (paraActualizar.length) {
        let updOk = 0;
        for (let i = 0; i < paraActualizar.length; i += BATCH) {
          const batch = paraActualizar.slice(i, i + BATCH);
          for (const [dId, sId, fi, cId, sb, em, codigo] of batch) {
            await pg.query(
              `UPDATE empleados
               SET departamento_id = COALESCE(departamento_id, $1),
                   sucursal_id     = COALESCE($2, sucursal_id),
                   fecha_ingreso   = COALESCE($3, fecha_ingreso),
                   cargo_id        = COALESCE($4, cargo_id),
                   salario_base    = COALESCE($5, salario_base),
                   email           = COALESCE(NULLIF(email, ''), $6),
                   updated_at      = $7
               WHERE codigo = $8`,
              [dId, sId, fi, cId, sb, em, NOW, codigo]
            );
            updOk++;
          }
          process.stdout.write(`\r  Actualizados: ${updOk}/${paraActualizar.length}  `);
        }
        console.log();
        log(`Datos actualizados en ${updOk} empleados existentes.`);
      }

      if (paraInsertar.length) {
        const cols = ['codigo', 'nombres', 'apellidos', 'email', 'cargo_id',
                      'sucursal_id', 'departamento_id', 'activo', 'fecha_ingreso',
                      'salario_base', 'aud_usuario', 'created_at', 'updated_at'];
        let insOk = 0;
        for (let i = 0; i < paraInsertar.length; i += BATCH) {
          const batch  = paraInsertar.slice(i, i + BATCH);
          const params = [];
          const rowParts = batch.map(row => {
            const ph = row.map(v => { params.push(v); return `$${params.length}`; });
            return `(${ph.join(',')})`;
          });
          await pg.query(
            `INSERT INTO empleados (${cols.join(',')}) VALUES ${rowParts.join(',')}
             ON CONFLICT (codigo) DO NOTHING`,
            params
          );
          insOk += batch.length;
          process.stdout.write(`\r  Insertados: ${insOk}/${paraInsertar.length}  `);
        }
        console.log();
        await pg.query(`SELECT setval('empleados_id_seq', (SELECT COALESCE(MAX(id), 1) FROM empleados))`);
        log(`${insOk} empleados nuevos insertados.`);
      }

      // Espejo de empleados nuevos en rrhh_db (el Observer de Laravel no corre desde Node)
      if (paraInsertar.length) {
        try {
          const codigos = paraInsertar.map(r => r[0]);
          const espejoRes = await pg.query(
            `SELECT id, codigo, nombres, apellidos, email, cargo_id, sucursal_id,
                    activo, aud_usuario, created_at, updated_at, fecha_ingreso, salario_base
             FROM empleados WHERE codigo = ANY($1)`,
            [codigos]
          );
          for (const e of espejoRes.rows) {
            await pgRrhh.query(
              `INSERT INTO empleados
                 (id, codigo, nombres, apellidos, email, cargo_id, sucursal_id, activo,
                  aud_usuario, created_at, updated_at, fecha_ingreso, salario_base, sync_excluido)
               VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,$11,$12,$13,false)
               ON CONFLICT (codigo) DO UPDATE SET
                 nombres=EXCLUDED.nombres, apellidos=EXCLUDED.apellidos,
                 email=EXCLUDED.email, activo=EXCLUDED.activo,
                 cargo_id=EXCLUDED.cargo_id, sucursal_id=EXCLUDED.sucursal_id,
                 updated_at=EXCLUDED.updated_at, fecha_ingreso=EXCLUDED.fecha_ingreso`,
              [e.id, e.codigo, e.nombres, e.apellidos, e.email ?? null,
               e.cargo_id ?? null, e.sucursal_id ?? null, e.activo,
               e.aud_usuario, e.created_at, e.updated_at, e.fecha_ingreso ?? null,
               e.salario_base ?? null]
            );
          }
          log(`${espejoRes.rows.length} empleados nuevos espejados en rrhh_db.empleados`);
        } catch (e) {
          log(`AVISO: No se pudo espejear empleados en rrhh_db: ${e.message}`);
          await dbLog.warning('espejo_rrhh_empleados', e.message, { codigos: paraInsertar.map(r => r[0]) });
        }
      }

      // Reconciliar ingresos_personal — corre siempre, no solo para nuevos.
      // Cubre: (a) empleados recién insertados en este run, (b) empleados que ya
      // estaban en RDS pero su registro de ingreso nunca fue creado (fallo anterior,
      // rehire, corrección de fecha_ingreso, etc.).
      try {
        // 1. Empleados activos con fecha_ingreso reciente (últimos 60 días)
        const { rows: empRecientes } = await pg.query(`
          SELECT e.id, e.nombres, e.apellidos, e.fecha_ingreso,
                 c.nombre AS cargo_nombre, s.nombre AS sucursal_nombre
          FROM empleados e
          LEFT JOIN cargos c     ON c.id = e.cargo_id
          LEFT JOIN sucursales s ON s.id = e.sucursal_id
          WHERE e.activo = true
            AND e.fecha_ingreso >= NOW() - INTERVAL '60 days'
        `);

        if (empRecientes.length) {
          // 2. De esos, cuáles ya tienen ingresos_personal en rrhh_db
          const empIds = empRecientes.map(r => r.id);
          const { rows: conIngreso } = await pgRrhh.query(
            `SELECT DISTINCT empleado_id FROM ingresos_personal WHERE empleado_id = ANY($1)`,
            [empIds]
          );
          const conIngresoSet = new Set(conIngreso.map(r => String(r.empleado_id)));
          const sinIngreso    = empRecientes.filter(r => !conIngresoSet.has(String(r.id)));

          let ingReconciliados = 0;
          for (const r of sinIngreso) {
            const nombre = `${r.nombres} ${r.apellidos}`.trim();
            const fi     = fmtDate(r.fecha_ingreso);
            const ingRes = await pgRrhh.query(
              `INSERT INTO ingresos_personal
                 (empleado_id, empleado_nombre, cargo_nombre, sucursal_nombre,
                  fecha_ingreso, confirmacion, aud_usuario, created_at, updated_at)
               VALUES ($1,$2,$3,$4,$5,'pendiente',$6,$7,$7)
               ON CONFLICT DO NOTHING
               RETURNING id`,
              [r.id, nombre, r.cargo_nombre, r.sucursal_nombre, fi, AUD, NOW]
            );
            if (ingRes.rows.length) {
              const ingresoId = ingRes.rows[0].id;
              const fechaFin  = fi ? (() => {
                const d = new Date(fi + 'T12:00:00Z');
                d.setUTCDate(d.getUTCDate() + 30);
                return d.toISOString().slice(0, 10);
              })() : null;
              await pgRrhh.query(
                `INSERT INTO periodos_prueba
                   (ingreso_id, empleado_id, fecha_inicio, fecha_fin_estimada,
                    estado, aud_usuario, created_at, updated_at)
                 VALUES ($1,$2,$3,$4,'en_prueba',$5,$6,$6)
                 ON CONFLICT DO NOTHING`,
                [ingresoId, r.id, fi, fechaFin, AUD, NOW]
              );
              ingReconciliados++;
            }
          }

          if (ingReconciliados > 0) {
            log(`${ingReconciliados} registro(s) de ingreso reconciliados en ingresos_personal.`);
          } else {
            log('ingresos_personal: todos los empleados recientes ya tienen registro.');
          }
        } else {
          log('ingresos_personal: sin empleados activos recientes que revisar.');
        }
      } catch (e) {
        log(`ERROR reconciliando ingresos_personal: ${e.message}`);
        await dbLog.error('reconciliar_ingresos_personal', e);
      }

      // Reconciliar plazas: asignar plaza_id a empleados activos sin plaza válida.
      // Match por nombre de cargo + departamento_id (tolerante a cargo_id duplicados).
      try {
        const { rows: sinPlaza } = await pg.query(`
          SELECT e.id AS emp_id, e.departamento_id, e.fecha_ingreso, cg.nombre AS cargo_nombre
          FROM empleados e
          JOIN cargos cg ON cg.id = e.cargo_id
          WHERE e.activo = true
            AND e.departamento_id IS NOT NULL
            AND (
              e.plaza_id IS NULL
              OR NOT EXISTS (
                SELECT 1 FROM plazas p
                WHERE p.id = e.plaza_id AND p.activo = true
                  AND p.departamento_id = e.departamento_id
              )
            )
        `);

        if (sinPlaza.length === 0) {
          log('Plazas: todos los empleados activos tienen plaza válida.');
        } else {
          let plazasAsignadas = 0;
          for (const emp of sinPlaza) {
            const { rows: candidatas } = await pg.query(`
              SELECT p.id FROM plazas p
              JOIN cargos cg ON cg.id = p.cargo_id
              WHERE p.departamento_id = $1
                AND cg.nombre = $2
                AND p.activo = true
                AND NOT EXISTS (
                  SELECT 1 FROM empleados e2
                  WHERE e2.plaza_id = p.id AND e2.activo = true
                )
              ORDER BY p.id LIMIT 1
            `, [emp.departamento_id, emp.cargo_nombre]);

            if (candidatas.length > 0 && !DRY_RUN) {
              const plazaId = candidatas[0].id;
              const fi = fmtDate(emp.fecha_ingreso);
              await pg.query(
                `UPDATE empleados SET plaza_id = $1, updated_at = NOW() WHERE id = $2`,
                [plazaId, emp.emp_id]
              );
              await pg.query(
                `UPDATE plazas SET estado = 'ocupada', updated_at = NOW() WHERE id = $1`,
                [plazaId]
              );
              await pg.query(`
                INSERT INTO plaza_historial
                  (plaza_id, empleado_id, motivo_entrada, fecha_inicio, aud_usuario, created_at, updated_at)
                VALUES ($1, $2, 'asignacion_automatica', COALESCE($3::date, CURRENT_DATE), $4, NOW(), NOW())
                ON CONFLICT DO NOTHING
              `, [plazaId, emp.emp_id, fi, AUD]);
              plazasAsignadas++;
            } else if (candidatas.length > 0) {
              plazasAsignadas++;
            }
          }
          log(`Plazas: ${plazasAsignadas} asignadas / ${sinPlaza.length} sin plaza válida (${sinPlaza.length - plazasAsignadas} sin plaza disponible)`);
        }
      } catch (e) {
        log(`AVISO: Error reconciliando plazas: ${e.message}`);
        await dbLog.warning('reconciliar_plazas', e.message, {});
      }

      const total   = await pg.query('SELECT COUNT(*) FROM empleados');
      const activos = await pg.query('SELECT COUNT(*) FROM empleados WHERE activo = true');
      log('\n==========================================');
      log('RESUMEN FASE 1');
      log(`  Empleados en RDS (total):  ${total.rows[0].count}`);
      log(`  Empleados activos:         ${activos.rows[0].count}`);
      log(`  Insertados esta ejecución: ${paraInsertar.length}`);
      log(`  Actualizados esta ejecución: ${paraActualizar.length}`);
      log('==========================================');
    } else {
      log('\n(dry-run) Sin cambios. Ejecuta sin --dry-run para aplicar.');
    }

    // ── FASE 2: EXPEDIENTE ────────────────────────────────────────────────────
    if (!SKIP_EXPEDIENTE) {
      const idRes = await pg.query('SELECT id, codigo FROM empleados WHERE activo = true AND codigo IS NOT NULL');
      const codigoToId = Object.fromEntries(idRes.rows.map(r => [String(r.codigo).trim(), Number(r.id)]));
      try {
        await syncExpedientes(mssqlPool, pg, pgRrhh, codigoToId);
      } catch (e) {
        log(`\nAVISO: Fase 2 (expediente) terminó con error — se continúa con Fase 3.\n  ${e.message}`);
        await dbLog.error('syncExpedientes_run', e, {}).catch(() => {});
      }
    } else {
      log('\n[--skip-expediente] Fase 2 omitida.');
    }

    // ── FASE 3: CUENTAS DE USUARIO ───────────────────────────────────────────
    if (!SKIP_CUENTAS) {
      await crearCuentasEmpleados(pg);
    } else {
      log('\n[--skip-cuentas] Fase 3 omitida.');
    }

  } finally {
    await Promise.all([mssqlPool.close(), pg.end(), pgRrhh.end()]).catch(() => {});
    await dbLog.end();
    log('Conexiones cerradas.');
  }
}

run().catch(async err => {
  console.error('\nERROR:', err.message ?? err);
  await dbLog.error('run', err).catch(() => {});
  await dbLog.end().catch(() => {});
  process.exit(1);
});
