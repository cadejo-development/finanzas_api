/**
 * ajuste_q2_nov_comprehensivo.js
 * Ajustes finales planilla_id=11 (Q2 Noviembre 2026):
 * 1. 2337 Williams Pineda: quitar asueto, neto=0 (RRHH tiene todo en 0)
 * 2. 1105 Azucena González: añadir vacaciones=150, neto=144.37
 * 3. Empleados con solo diff de liquido: actualizar salario_neto=RRHH.liquido
 *
 * Uso:
 *   node database/ajuste_q2_nov_comprehensivo.js         → dry-run
 *   node database/ajuste_q2_nov_comprehensivo.js --apply → aplica
 */
require('dotenv').config({ path: require('path').join(__dirname, '..', '.env') });
const XLSX = require('xlsx');
const { Client } = require('pg');

const PLANILLA_ID = 11;
const RRHH_FILE = 'C:\\Users\\administrator\\Downloads\\PLANILLA DE SALARIOS 2QNOVIEMBRE2026.xlsx';
const TOL = 0.05;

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

const R = { COD: 0, HRS_FER_CNT: 9, VACACIONES: 12, LIQUIDO: 41 };
const n = v => (v === null || v === '' || v === undefined) ? 0 : parseFloat(v) || 0;

// Alias: código DB → código en RRHH Excel
const ALIAS_DB_TO_RRHH = { '2557': '2556' };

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
      vac:     n(row[R.VACACIONES]),
      liquido: n(row[R.LIQUIDO]),
    };
  }

  const pgCore = new Client(cfgCore);
  const pgRrhh = new Client(cfgRrhh);
  await pgCore.connect();
  await pgRrhh.connect();

  // Leer todas las líneas activas de la planilla
  const lineasR = await pgRrhh.query(
    `SELECT pl.empleado_id, e.codigo,
            pl.dias_asueto, pl.salario_asueto, pl.vacaciones,
            pl.salario_neto
     FROM planilla_lineas pl
     JOIN empleados e ON e.id = pl.empleado_id
     WHERE pl.planilla_id=$1 AND pl.estado='activo'
     ORDER BY e.codigo`,
    [PLANILLA_ID]
  );

  console.log(`\n=== AJUSTE COMPREHENSIVO Q2 NOV 2026 — planilla_id=${PLANILLA_ID} ===`);
  console.log(`Modo: ${apply ? '⚡ APLICANDO' : '👁 SOLO LECTURA'}\n`);

  let cambios = 0;
  for (const linea of lineasR.rows) {
    const rrhhCod = ALIAS_DB_TO_RRHH[linea.codigo] || linea.codigo;
    const rrhh = rrhhMap[rrhhCod];
    if (!rrhh) continue;

    const dbFer   = parseInt(linea.dias_asueto) > 0 ? 1 : 0;
    const dbVac   = parseFloat(linea.vacaciones || 0);
    const dbNeto  = parseFloat(linea.salario_neto || 0);

    // Verificar si hay alguna diferencia
    const ferDiff  = dbFer !== rrhh.fer;
    const vacDiff  = Math.abs(dbVac - rrhh.vac) > TOL;
    const netoDiff = Math.abs(dbNeto - rrhh.liquido) > TOL;

    if (!ferDiff && !vacDiff && !netoDiff) continue;

    cambios++;
    const cod = linea.codigo.padStart(4);

    // Construir descripción del cambio
    const parts = [];
    if (ferDiff)  parts.push(`fer: ${dbFer}→${rrhh.fer}`);
    if (vacDiff)  parts.push(`vac: $${dbVac.toFixed(2)}→$${rrhh.vac.toFixed(2)}`);
    if (netoDiff) parts.push(`neto: $${dbNeto.toFixed(2)}→$${rrhh.liquido.toFixed(2)}`);
    console.log(`  ${cod}  ${parts.join('  ')}`);

    if (!apply) continue;

    if (ferDiff || vacDiff || netoDiff) {
      let query, params;

      if (ferDiff && rrhh.fer === 0 && vacDiff && rrhh.vac > 0) {
        // quitar asueto + añadir vacaciones (caso especial)
        query = `UPDATE planilla_lineas SET dias_asueto=0, salario_asueto=0, vacaciones=$1, salario_neto=$2, updated_at=now()
                 WHERE planilla_id=$3 AND empleado_id=$4 AND estado='activo'`;
        params = [rrhh.vac, rrhh.liquido, PLANILLA_ID, linea.empleado_id];
      } else if (ferDiff && rrhh.fer === 0) {
        // quitar asueto
        query = `UPDATE planilla_lineas SET dias_asueto=0, salario_asueto=0, salario_neto=$1, updated_at=now()
                 WHERE planilla_id=$2 AND empleado_id=$3 AND estado='activo'`;
        params = [rrhh.liquido, PLANILLA_ID, linea.empleado_id];
      } else if (vacDiff && rrhh.vac > 0) {
        // añadir vacaciones
        query = `UPDATE planilla_lineas SET vacaciones=$1, salario_neto=$2, updated_at=now()
                 WHERE planilla_id=$3 AND empleado_id=$4 AND estado='activo'`;
        params = [rrhh.vac, rrhh.liquido, PLANILLA_ID, linea.empleado_id];
      } else {
        // solo ajuste de neto
        query = `UPDATE planilla_lineas SET salario_neto=$1, updated_at=now()
                 WHERE planilla_id=$2 AND empleado_id=$3 AND estado='activo'`;
        params = [rrhh.liquido, PLANILLA_ID, linea.empleado_id];
      }

      await pgRrhh.query(query, params);
      console.log(`    ✓ aplicado`);
    }
  }

  console.log(`\n${'═'.repeat(50)}`);
  if (!apply) {
    console.log(`⚠️  ${cambios} cambios pendientes. Pasa --apply para ejecutar.`);
  } else {
    console.log(`✅ ${cambios} líneas actualizadas.`);
    console.log('   ⚠️  NO recalcules la planilla.');
  }

  await pgCore.end();
  await pgRrhh.end();
}
main().catch(e => { console.error('ERROR:', e.message); process.exit(1); });
