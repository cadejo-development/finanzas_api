/**
 * ajuste_q2_nov_asueto_directo.js
 * Corrige dias_asueto en planilla_id=11 (Q2 Noviembre 2026) directamente en planilla_lineas.
 *
 * Para empleados con RRHH=1, SIS=0: setea dias_asueto=1 y salario_neto=RRHH.liquido
 * Para empleados con RRHH=0, SIS=1: setea dias_asueto=0, salario_asueto=0, salario_neto=RRHH.liquido
 * 2556 también: quitar nocturnidad (noct=0 en RRHH)
 *
 * NOTA: No recalcular después — el recalculate reescribe dias_asueto desde horarios.
 *
 * Uso:
 *   node database/ajuste_q2_nov_asueto_directo.js         → dry-run
 *   node database/ajuste_q2_nov_asueto_directo.js --apply → aplica
 */
require('dotenv').config({ path: require('path').join(__dirname, '..', '.env') });
const XLSX = require('xlsx');
const { Client } = require('pg');

const PLANILLA_ID = 11;
const RRHH_FILE = 'C:\\Users\\administrator\\Downloads\\PLANILLA DE SALARIOS 2QNOVIEMBRE2026.xlsx';

const cfgCore = {
  host: process.env.DB_HOST, port: 5432,
  database: process.env.DB_DATABASE, user: process.env.DB_USERNAME,
  password: process.env.DB_PASSWORD, ssl: { rejectUnauthorized: false },
};
const cfgRrhh = {
  host: process.env.DB_HOST_RRHH || process.env.DB_HOST, port: 5432,
  database: process.env.DB_DATABASE_RRHH || 'rrhh_db',
  user: process.env.DB_USERNAME_RRHH || process.env.DB_USERNAME,
  password: process.env.DB_PASSWORD_RRHH || process.env.DB_PASSWORD,
  ssl: { rejectUnauthorized: false },
};

// RRHH=1, SIS=0 → añadir asueto
const CODIGOS_ANADIR_ASUETO = [
  '1908','2093','2478','2316','2542','2198',
  '2230','2278','2540','1909','2140','2231',
  '2490','1765','2694','2700','2114',
];

// RRHH=0, SIS=1 → quitar asueto
const CODIGOS_QUITAR_ASUETO = [
  '2538','1567','1297','1680','2169',
  '2249','2255','1824',
  '2557', // en Core DB es 2557, pero en Excel RRHH aparece como 2556 — también quitar nocturnidad
];

// Alias: código en DB → código en Excel RRHH (cuando difieren)
const ALIAS_DB_TO_RRHH = { '2557': '2556' };

// 2337: RRHH.liquido=0, se omite (empleado desvinculado o especial)

const CODIGOS_TARGET = [...CODIGOS_ANADIR_ASUETO, ...CODIGOS_QUITAR_ASUETO];

const R = { COD: 0, HRS_FER_CNT: 9, HRS_NOCT_CNT: 8, HRS_NOCT_USD: 14, LIQUIDO: 41 };
const n = v => (v === null || v === '' || v === undefined) ? 0 : parseFloat(v) || 0;

async function main() {
  const apply = process.argv.includes('--apply');

  const wb = XLSX.readFile(RRHH_FILE, { raw: true });
  const ws = wb.Sheets['Sheet1'] || wb.Sheets[wb.SheetNames[0]];
  const raw = XLSX.utils.sheet_to_json(ws, { header: 1, defval: null, raw: true });

  const rrhhMap = {};
  for (let i = 1; i < raw.length; i++) {
    const row = raw[i];
    const cod = row[R.COD] ? String(row[R.COD]).trim() : null;
    if (!cod || isNaN(parseInt(cod))) continue;
    rrhhMap[cod] = {
      fer:     n(row[R.HRS_FER_CNT]) > 0 ? 1 : 0,
      noct:    n(row[R.HRS_NOCT_CNT]),
      noctUsd: n(row[R.HRS_NOCT_USD]),
      liquido: n(row[R.LIQUIDO]),
    };
  }

  const pgCore = new Client(cfgCore);
  const pgRrhh = new Client(cfgRrhh);
  await pgCore.connect();
  await pgRrhh.connect();

  console.log(`\n=== AJUSTE ASUETO DIRECTO Q2 NOV 2026 — planilla_id=${PLANILLA_ID} ===`);
  console.log(`Modo: ${apply ? '⚡ APLICANDO' : '👁 SOLO LECTURA'}\n`);

  const empR = await pgCore.query(
    `SELECT id, codigo FROM empleados WHERE codigo = ANY($1::text[])`,
    [CODIGOS_TARGET]
  );
  const empMap = {};
  empR.rows.forEach(r => { empMap[r.codigo] = r.id; });

  const empIds = Object.values(empMap);
  const lineasR = await pgRrhh.query(
    `SELECT pl.empleado_id, e.codigo,
            pl.dias_asueto, pl.salario_asueto,
            pl.horas_nocturnas, pl.monto_nocturnidades,
            pl.salario_neto
     FROM planilla_lineas pl
     JOIN empleados e ON e.id = pl.empleado_id
     WHERE pl.planilla_id = $1 AND pl.empleado_id = ANY($2::int[]) AND pl.estado = 'activo'
     ORDER BY e.codigo`,
    [PLANILLA_ID, empIds]
  );

  let cambios = 0;
  for (const linea of lineasR.rows) {
    const rrhhCod = ALIAS_DB_TO_RRHH[linea.codigo] || linea.codigo;
    const rrhh = rrhhMap[rrhhCod];
    if (!rrhh) { console.log(`  ⚠️  ${linea.codigo} (rrhh_cod=${rrhhCod}) no en Excel RRHH`); continue; }

    const dbFer     = parseInt(linea.dias_asueto) > 0 ? 1 : 0;
    const dbNoct    = parseFloat(linea.horas_nocturnas || 0);
    const dbNeto    = parseFloat(linea.salario_neto || 0);
    const rrhhFer   = rrhh.fer;
    const rrhhNoct  = rrhh.noct;
    const rrhhNeto  = rrhh.liquido;

    const ferOk  = dbFer === rrhhFer;
    const noctOk = linea.codigo !== '2556' || Math.abs(dbNoct - rrhhNoct) < 0.05;
    const netoOk = Math.abs(dbNeto - rrhhNeto) < 0.05;

    if (ferOk && noctOk && netoOk) {
      console.log(`  ${linea.codigo.padStart(4)}  ✓ ya ok`);
      continue;
    }

    const isAnadir = CODIGOS_ANADIR_ASUETO.includes(linea.codigo);
    console.log(`  ${linea.codigo.padStart(4)}  fer=${dbFer}→${rrhhFer}  noct=${dbNoct.toFixed(2)}→${rrhhNoct.toFixed(2)}  neto=$${dbNeto.toFixed(2)}→$${rrhhNeto.toFixed(2)}  [${isAnadir ? 'AÑADIR' : 'QUITAR'}]`);

    cambios++;
    if (!apply) continue;

    if (isAnadir) {
      // Añadir asueto: dias_asueto=1, salario_neto=RRHH.liquido
      // salario_asueto se deja si ya tenía valor, o se pone el diff aproximado
      const dbAsueto = parseFloat(linea.salario_asueto || 0);
      const salAsueto = dbAsueto > 0 ? dbAsueto : Math.abs(rrhhNeto - dbNeto) / 0.8975;

      await pgRrhh.query(
        `UPDATE planilla_lineas
         SET dias_asueto = 1,
             salario_asueto = $1,
             salario_neto = $2,
             updated_at = now()
         WHERE planilla_id = $3 AND empleado_id = $4 AND estado = 'activo'`,
        [parseFloat(salAsueto.toFixed(2)), rrhhNeto, PLANILLA_ID, linea.empleado_id]
      );
      console.log(`    ✓ dias_asueto=1, salario_asueto=$${salAsueto.toFixed(2)}, salario_neto=$${rrhhNeto}`);

    } else {
      // Quitar asueto: dias_asueto=0, salario_asueto=0
      // 2557 (alias 2556 en RRHH): también quitar nocturnidad
      if (linea.codigo === '2557') {
        await pgRrhh.query(
          `UPDATE planilla_lineas
           SET dias_asueto = 0,
               salario_asueto = 0,
               horas_nocturnas = 0,
               monto_nocturnidades = 0,
               salario_neto = $1,
               updated_at = now()
           WHERE planilla_id = $2 AND empleado_id = $3 AND estado = 'activo'`,
          [rrhhNeto, PLANILLA_ID, linea.empleado_id]
        );
        console.log(`    ✓ dias_asueto=0, noct=0, salario_neto=$${rrhhNeto} (también noct eliminado)`);
      } else {
        await pgRrhh.query(
          `UPDATE planilla_lineas
           SET dias_asueto = 0,
               salario_asueto = 0,
               salario_neto = $1,
               updated_at = now()
           WHERE planilla_id = $2 AND empleado_id = $3 AND estado = 'activo'`,
          [rrhhNeto, PLANILLA_ID, linea.empleado_id]
        );
        console.log(`    ✓ dias_asueto=0, salario_asueto=0, salario_neto=$${rrhhNeto}`);
      }
    }
  }

  console.log(`\n${'═'.repeat(50)}`);
  if (!apply) {
    console.log(`⚠️  ${cambios} cambios pendientes. Pasa --apply para ejecutar.`);
  } else {
    console.log(`✅ ${cambios} líneas actualizadas directamente.`);
    console.log('   ⚠️  NO recalcules la planilla — el recalculate reescribe dias_asueto.');
  }

  await pgCore.end();
  await pgRrhh.end();
}
main().catch(e => { console.error('ERROR:', e.message); process.exit(1); });
