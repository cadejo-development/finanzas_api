/**
 * ajuste_q2_nov_he_directo.js
 * Para 14 empleados donde horas_extras_override está seteado pero horas_extras=0:
 * Actualiza planilla_lineas directamente (horas_extras + monto_horas_extras)
 * usando los montos del Excel RRHH. Mismo efecto que updateHorasOverride.
 *
 * NOTA: No recalcular después — el recalculate no aplica el override para estos empleados.
 *
 * Uso:
 *   node database/ajuste_q2_nov_he_directo.js         → dry-run
 *   node database/ajuste_q2_nov_he_directo.js --apply → aplica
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

// Empleados con horas_extras=0 en DB pero override>0 (RRHH tiene extras)
const CODIGOS_TARGET = [
  '2563','2416','2527','2140','2190','2467',
  '2525','2555','2561','2585','2599','2604',
  '2614','2620','2640','2667',
];

const R = { COD: 0, HRS_EXT_CNT: 7, HRS_EXT_USD: 13, LIQUIDO: 41 };
const n = v => (v === null || v === '' || v === undefined) ? 0 : parseFloat(v) || 0;

async function main() {
  const apply = process.argv.includes('--apply');

  // Leer Excel RRHH
  const wb = XLSX.readFile(RRHH_FILE, { raw: true });
  const ws = wb.Sheets['Sheet1'] || wb.Sheets[wb.SheetNames[0]];
  const raw = XLSX.utils.sheet_to_json(ws, { header: 1, defval: null, raw: true });

  const rrhhMap = {};
  for (let i = 1; i < raw.length; i++) {
    const row = raw[i];
    const cod = row[R.COD] ? String(row[R.COD]).trim() : null;
    if (!cod || isNaN(parseInt(cod))) continue;
    rrhhMap[cod] = { he: n(row[R.HRS_EXT_CNT]), heUsd: n(row[R.HRS_EXT_USD]), liquido: n(row[R.LIQUIDO]) };
  }

  const pgCore = new Client(cfgCore);
  const pgRrhh = new Client(cfgRrhh);
  await pgCore.connect();
  await pgRrhh.connect();

  console.log(`\n=== AJUSTE HE DIRECTO Q2 NOV 2026 — planilla_id=${PLANILLA_ID} ===`);
  console.log(`Modo: ${apply ? '⚡ APLICANDO' : '👁 SOLO LECTURA'}\n`);

  const empR = await pgCore.query(
    `SELECT id, codigo FROM empleados WHERE codigo = ANY($1::text[])`, [CODIGOS_TARGET]
  );
  const empMap = {};
  empR.rows.forEach(r => { empMap[r.codigo] = r.id; });

  const empIds = Object.values(empMap);
  const lineasR = await pgRrhh.query(
    `SELECT pl.empleado_id, e.codigo,
            pl.horas_extras, pl.monto_horas_extras, pl.salario_neto,
            pl.horas_extras_override, pl.salario_base
     FROM planilla_lineas pl
     JOIN empleados e ON e.id = pl.empleado_id
     WHERE pl.planilla_id = $1 AND pl.empleado_id = ANY($2::int[]) AND pl.estado = 'activo'
     ORDER BY e.codigo
    `,
    [PLANILLA_ID, empIds]
  );

  let cambios = 0;
  for (const linea of lineasR.rows) {
    const rrhh = rrhhMap[linea.codigo];
    if (!rrhh) { console.log(`  ⚠️  ${linea.codigo} no en Excel`); continue; }

    const heActual = parseFloat(linea.horas_extras || 0);
    const heOverride = linea.horas_extras_override !== null ? parseFloat(linea.horas_extras_override) : null;

    console.log(`  ${linea.codigo.padStart(4)}  he=${String(heActual).padStart(5)}→${String(rrhh.he).padStart(5)}  monto_he=$${rrhh.heUsd.toFixed(2)}  liquido_rrhh=$${rrhh.liquido.toFixed(2)}`);

    const salNeto = parseFloat(linea.salario_neto || 0);
    const heOk = Math.abs(heActual - rrhh.he) < 0.05;
    const netoOk = Math.abs(salNeto - rrhh.liquido) < 0.05;

    if (heOk && netoOk) {
      console.log(`    ya ok (neto=$${salNeto.toFixed(2)})`);
      continue;
    }

    cambios++;
    if (!apply) continue;

    await pgRrhh.query(
      `UPDATE planilla_lineas
       SET horas_extras = $1,
           monto_horas_extras = $2,
           horas_extras_override = $1,
           salario_neto = $3,
           updated_at = now()
       WHERE planilla_id = $4 AND empleado_id = $5 AND estado = 'activo'`,
      [rrhh.he, rrhh.heUsd, rrhh.liquido, PLANILLA_ID, linea.empleado_id]
    );
    console.log(`    ✓ he=${rrhh.he}, monto_he=$${rrhh.heUsd}, salario_neto=$${rrhh.liquido}`);
  }

  console.log(`\n══════════════════════════════════════════════`);
  if (!apply) {
    console.log(`⚠️  ${cambios} cambios pendientes. Pasa --apply para ejecutar.`);
  } else {
    console.log(`✅ ${cambios} líneas actualizadas directamente.`);
    console.log('   ⚠️  NO recalcules la planilla — el recalculate no aplica estos overrides.');
  }

  await pgCore.end();
  await pgRrhh.end();
}
main().catch(e => { console.error('ERROR:', e.message); process.exit(1); });
