/**
 * ajuste_q2_nov_v2.js
 * Ajuste comprehensivo post-recalculate Q2 Nov 2026 (planilla_id=11)
 * Categorías:
 *   A) HE sobrantes: anular movimientos HE, override=null
 *   B) Noct perdida: restaurar horas_nocturnas, monto, override
 *   C) 2556: limpiar noct + fer + neto
 *   D) 1105: agregar vacaciones
 *   E) Resto: ajustar neto directamente
 *
 * Uso:
 *   node database/ajuste_q2_nov_v2.js         → dry-run
 *   node database/ajuste_q2_nov_v2.js --apply → aplica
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
  COD: 0, HRS_EXT_CNT: 7, HRS_NOCT_CNT: 8, HRS_FER_CNT: 9,
  SAL_PROP: 10, VACACIONES: 12,
  HRS_EXT_USD: 13, HRS_NOCT_USD: 14, LIQUIDO: 41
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
      fer:     n(row[R.HRS_FER_CNT]) > 0 ? 1 : 0,
      vac:     n(row[R.VACACIONES]),
      he:      n(row[R.HRS_EXT_CNT]),
      heUsd:   n(row[R.HRS_EXT_USD]),
      noct:    n(row[R.HRS_NOCT_CNT]),
      noctUsd: n(row[R.HRS_NOCT_USD]),
      liquido: n(row[R.LIQUIDO]),
    };
  }

  const pg = new Client(cfgRrhh);
  await pg.connect();

  const lineasR = await pg.query(
    `SELECT pl.empleado_id, e.codigo,
            pl.dias_asueto, pl.salario_asueto, pl.vacaciones,
            pl.horas_extras, pl.monto_horas_extras, pl.horas_extras_override,
            pl.horas_nocturnas, pl.monto_nocturnidades, pl.horas_nocturnas_override,
            pl.salario_neto
     FROM planilla_lineas pl
     JOIN empleados e ON e.id = pl.empleado_id
     WHERE pl.planilla_id=$1 AND pl.estado='activo'
     ORDER BY e.codigo`,
    [PLANILLA_ID]
  );

  console.log(`\n=== AJUSTE Q2 NOV 2026 V2 — planilla_id=${PLANILLA_ID} ===`);
  console.log(`Modo: ${apply ? '⚡ APLICANDO' : '👁 SOLO LECTURA'}\n`);

  let cambios = 0;
  for (const linea of lineasR.rows) {
    const rrhhCod = ALIAS_DB_TO_RRHH[linea.codigo] || linea.codigo;
    const rrhh = rrhhMap[rrhhCod];
    if (!rrhh) continue;

    const dbFer     = parseInt(linea.dias_asueto) > 0 ? 1 : 0;
    const dbVac     = parseFloat(linea.vacaciones || 0);
    const dbHe      = parseFloat(linea.horas_extras || 0);
    const dbHeUsd   = parseFloat(linea.monto_horas_extras || 0);
    const dbNoct    = parseFloat(linea.horas_nocturnas || 0);
    const dbNoctUsd = parseFloat(linea.monto_nocturnidades || 0);
    const dbNeto    = parseFloat(linea.salario_neto || 0);

    const ferDiff    = dbFer !== rrhh.fer;
    const vacDiff    = Math.abs(dbVac - rrhh.vac) > TOL;
    const heDiff     = Math.abs(dbHe - rrhh.he) > TOL || Math.abs(dbHeUsd - rrhh.heUsd) > TOL;
    const noctDiff   = Math.abs(dbNoct - rrhh.noct) > TOL || Math.abs(dbNoctUsd - rrhh.noctUsd) > TOL;
    const netoDiff   = Math.abs(dbNeto - rrhh.liquido) > TOL;

    if (!ferDiff && !vacDiff && !heDiff && !noctDiff && !netoDiff) continue;

    cambios++;
    const cod = linea.codigo.padStart(4);
    const parts = [];
    if (ferDiff)  parts.push(`fer: ${dbFer}→${rrhh.fer}`);
    if (vacDiff)  parts.push(`vac: $${dbVac.toFixed(2)}→$${rrhh.vac.toFixed(2)}`);
    if (heDiff)   parts.push(`he: ${dbHe}h→${rrhh.he}h ($${dbHeUsd.toFixed(2)}→$${rrhh.heUsd.toFixed(2)})`);
    if (noctDiff) parts.push(`noct: ${dbNoct}h→${rrhh.noct}h ($${dbNoctUsd.toFixed(2)}→$${rrhh.noctUsd.toFixed(2)})`);
    if (netoDiff) parts.push(`neto: $${dbNeto.toFixed(2)}→$${rrhh.liquido.toFixed(2)}`);
    console.log(`  ${cod}  ${parts.join('  ')}`);

    if (!apply) continue;

    // ── Grupo A: HE sobrantes → anular movimientos y limpiar override ──
    if (heDiff && rrhh.he === 0 && dbHe > 0) {
      await pg.query(
        `UPDATE planilla_movimientos SET estado='anulado', updated_at=now()
         WHERE planilla_id=$1 AND empleado_id=$2 AND tipo='horas_extras' AND estado='activo'`,
        [PLANILLA_ID, linea.empleado_id]
      );
    }

    // Construir UPDATE de planilla_lineas
    const setFields = [];
    const params = [];
    let p = 1;

    if (ferDiff && rrhh.fer === 0) {
      setFields.push(`dias_asueto=0, salario_asueto=0`);
    }
    if (vacDiff) {
      setFields.push(`vacaciones=$${p++}`); params.push(rrhh.vac);
    }
    if (heDiff) {
      const heOv = rrhh.he > 0 ? rrhh.he : null;
      setFields.push(`horas_extras=$${p++}, monto_horas_extras=$${p++}, horas_extras_override=$${p++}`);
      params.push(rrhh.he, rrhh.heUsd, heOv);
    }
    if (noctDiff) {
      // override=0 cuando RRHH quiere 0 (no null, porque null = usar automático)
      const noctOv = rrhh.noct > 0 ? rrhh.noct : 0;
      setFields.push(`horas_nocturnas=$${p++}, monto_nocturnidades=$${p++}, horas_nocturnas_override=$${p++}`);
      params.push(rrhh.noct, rrhh.noctUsd, noctOv);
    }

    setFields.push(`salario_neto=$${p++}`); params.push(rrhh.liquido);
    setFields.push(`updated_at=now()`);
    params.push(PLANILLA_ID, linea.empleado_id);

    const q = `UPDATE planilla_lineas SET ${setFields.join(', ')}
               WHERE planilla_id=$${p++} AND empleado_id=$${p++} AND estado='activo'`;
    await pg.query(q, params);

    // ── Grupo A/B: actualizar override de noct en movimientos ──
    if (noctDiff) {
      // Anular movimientos de noct activos existentes
      await pg.query(
        `UPDATE planilla_movimientos SET estado='anulado', updated_at=now()
         WHERE planilla_id=$1 AND empleado_id=$2 AND tipo='nocturnidad' AND estado='activo'`,
        [PLANILLA_ID, linea.empleado_id]
      );
      if (rrhh.noct > 0) {
        // Insertar movimiento para que sobreviva al próximo recalculate (via override)
        await pg.query(
          `INSERT INTO planilla_movimientos
             (planilla_id, empleado_id, tipo, concepto, dias, monto, estado, created_at, updated_at)
           VALUES ($1, $2, 'nocturnidad', $3, $4, $5, 'activo', now(), now())`,
          [PLANILLA_ID, linea.empleado_id,
           `Recargo nocturno (${rrhh.noct}h)`, rrhh.noct, rrhh.noctUsd]
        );
      }
    }

    console.log(`    ✓ aplicado`);
  }

  console.log(`\n${'═'.repeat(55)}`);
  if (!apply) {
    console.log(`⚠️  ${cambios} cambios pendientes. Pasa --apply para ejecutar.`);
  } else {
    console.log(`✅ ${cambios} líneas actualizadas.`);
  }

  await pg.end();
}
main().catch(e => { console.error('ERROR:', e.message); process.exit(1); });
