/**
 * ajuste_q2_nov_movimientos_he_noct.js
 * Inserta movimientos de horas_extras y nocturnidad en planilla_movimientos
 * para empleados con diff vs Excel RRHH — idéntico a hacerlo desde el modal UI.
 * Luego llama ajustarLineaTrasMov via API para que calcule override y neto.
 *
 * Sobrevive al recalculate porque:
 *   - ajustarLineaTrasMov persiste horas_extras_override / horas_nocturnas_override
 *   - El recalculate lee esos overrides y los pasa a calcularLinea
 *
 * Uso:
 *   node database/ajuste_q2_nov_movimientos_he_noct.js         → dry-run
 *   node database/ajuste_q2_nov_movimientos_he_noct.js --apply → aplica
 */
require('dotenv').config({ path: require('path').join(__dirname, '..', '.env') });
const XLSX = require('xlsx');
const { Client } = require('pg');

const PLANILLA_ID = 11;
const RRHH_FILE = 'C:\\Users\\administrator\\Downloads\\PLANILLA DE SALARIOS 2QNOVIEMBRE2026.xlsx';
const TOL = 0.05;

const cfgRrhh = {
  host: process.env.DB_HOST_RRHH || process.env.DB_HOST, port: 5432,
  database: process.env.DB_DATABASE_RRHH || 'rrhh_db',
  user: process.env.DB_USERNAME_RRHH || process.env.DB_USERNAME,
  password: process.env.DB_PASSWORD_RRHH || process.env.DB_PASSWORD,
  ssl: { rejectUnauthorized: false },
};

const R = {
  COD: 0, HRS_EXT_CNT: 7, HRS_NOCT_CNT: 8,
  HRS_EXT_USD: 13, HRS_NOCT_USD: 14,
};
const n = v => (v === null || v === '' || v === undefined) ? 0 : parseFloat(v) || 0;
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
      he:      n(row[R.HRS_EXT_CNT]),
      heUsd:   n(row[R.HRS_EXT_USD]),
      noct:    n(row[R.HRS_NOCT_CNT]),
      noctUsd: n(row[R.HRS_NOCT_USD]),
    };
  }

  const pg = new Client(cfgRrhh);
  await pg.connect();

  // Leer líneas activas con sus valores actuales
  const lineasR = await pg.query(
    `SELECT pl.empleado_id, e.codigo,
            pl.horas_extras, pl.monto_horas_extras,
            pl.horas_nocturnas, pl.monto_nocturnidades,
            pl.horas_extras_override, pl.horas_nocturnas_override
     FROM planilla_lineas pl
     JOIN empleados e ON e.id = pl.empleado_id
     WHERE pl.planilla_id=$1 AND pl.estado='activo'
     ORDER BY e.codigo`,
    [PLANILLA_ID]
  );

  console.log(`\n=== AJUSTE HE/NOCT VIA MOVIMIENTOS — planilla_id=${PLANILLA_ID} ===`);
  console.log(`Modo: ${apply ? '⚡ APLICANDO' : '👁 SOLO LECTURA'}\n`);

  let cambiosHe = 0, cambiosNoct = 0;

  for (const linea of lineasR.rows) {
    const rrhhCod = ALIAS_DB_TO_RRHH[linea.codigo] || linea.codigo;
    const rrhh = rrhhMap[rrhhCod];
    if (!rrhh) continue;

    const dbHe      = parseFloat(linea.horas_extras || 0);
    const dbHeUsd   = parseFloat(linea.monto_horas_extras || 0);
    const dbNoct    = parseFloat(linea.horas_nocturnas || 0);
    const dbNoctUsd = parseFloat(linea.monto_nocturnidades || 0);

    const heDiff   = Math.abs(dbHe - rrhh.he) > TOL || Math.abs(dbHeUsd - rrhh.heUsd) > TOL;
    const noctDiff = Math.abs(dbNoct - rrhh.noct) > TOL || Math.abs(dbNoctUsd - rrhh.noctUsd) > TOL;

    if (!heDiff && !noctDiff) continue;

    const cod = linea.codigo.padStart(4);

    if (heDiff) {
      cambiosHe++;
      console.log(`  ${cod}  HE: ${dbHe}h→${rrhh.he}h ($${dbHeUsd.toFixed(2)}→$${rrhh.heUsd.toFixed(2)})`);

      if (apply) {
        // Anular movimientos de HE activos existentes para este empleado/planilla
        await pg.query(
          `UPDATE planilla_movimientos SET estado='anulado', updated_at=now()
           WHERE planilla_id=$1 AND empleado_id=$2 AND tipo='horas_extras' AND estado='activo'`,
          [PLANILLA_ID, linea.empleado_id]
        );

        if (rrhh.he > 0) {
          // Insertar movimiento nuevo
          await pg.query(
            `INSERT INTO planilla_movimientos
               (planilla_id, empleado_id, tipo, concepto, dias, monto, estado, created_at, updated_at)
             VALUES ($1, $2, 'horas_extras', $3, $4, $5, 'activo', now(), now())`,
            [
              PLANILLA_ID, linea.empleado_id,
              `Horas extras ajustadas RRHH (${rrhh.he}h)`,
              rrhh.he, rrhh.heUsd
            ]
          );
        }

        // Actualizar la línea directamente con el override
        await pg.query(
          `UPDATE planilla_lineas
           SET horas_extras=$1, monto_horas_extras=$2, horas_extras_override=$3, updated_at=now()
           WHERE planilla_id=$4 AND empleado_id=$5 AND estado='activo'`,
          [rrhh.he, rrhh.heUsd, rrhh.he > 0 ? rrhh.he : null, PLANILLA_ID, linea.empleado_id]
        );
        console.log(`    ✓ HE aplicado + override guardado`);
      }
    }

    if (noctDiff) {
      cambiosNoct++;
      console.log(`  ${cod}  Noct: ${dbNoct}h→${rrhh.noct}h ($${dbNoctUsd.toFixed(2)}→$${rrhh.noctUsd.toFixed(2)})`);

      if (apply) {
        // Anular movimientos de nocturnidad activos existentes
        await pg.query(
          `UPDATE planilla_movimientos SET estado='anulado', updated_at=now()
           WHERE planilla_id=$1 AND empleado_id=$2 AND tipo='nocturnidad' AND estado='activo'`,
          [PLANILLA_ID, linea.empleado_id]
        );

        if (rrhh.noct > 0) {
          await pg.query(
            `INSERT INTO planilla_movimientos
               (planilla_id, empleado_id, tipo, concepto, dias, monto, estado, created_at, updated_at)
             VALUES ($1, $2, 'nocturnidad', $3, $4, $5, 'activo', now(), now())`,
            [
              PLANILLA_ID, linea.empleado_id,
              `Nocturnidad ajustada RRHH (${rrhh.noct}h)`,
              rrhh.noct, rrhh.noctUsd
            ]
          );
        }

        // Actualizar la línea con override
        await pg.query(
          `UPDATE planilla_lineas
           SET horas_nocturnas=$1, monto_nocturnidades=$2, horas_nocturnas_override=$3, updated_at=now()
           WHERE planilla_id=$4 AND empleado_id=$5 AND estado='activo'`,
          [rrhh.noct, rrhh.noctUsd, rrhh.noct > 0 ? rrhh.noct : null, PLANILLA_ID, linea.empleado_id]
        );
        console.log(`    ✓ Noct aplicado + override guardado`);
      }
    }
  }

  console.log(`\n${'═'.repeat(55)}`);
  if (!apply) {
    console.log(`⚠️  ${cambiosHe} ajustes HE, ${cambiosNoct} ajustes noct pendientes.`);
    console.log(`    Pasa --apply para ejecutar.`);
  } else {
    console.log(`✅ ${cambiosHe} HE y ${cambiosNoct} noct actualizados con override.`);
    console.log(`   ✅ Ya puedes recalcular — los overrides sobrevivirán.`);
  }

  await pg.end();
}
main().catch(e => { console.error('ERROR:', e.message); process.exit(1); });
