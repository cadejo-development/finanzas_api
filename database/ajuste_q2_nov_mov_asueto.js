/**
 * ajuste_q2_nov_mov_asueto.js
 * Corrige asueto Q2 Noviembre 2026 (planilla_id=11) a través de planilla_movimientos.
 * Esto sobrevive recalculates porque el snapshot preserva tipos manuales.
 *
 * ANADIR (RRHH=1, SIS=0):
 *   - INSERT planilla_movimientos tipo='asueto_manual', monto=salBase/30
 *   - Actualiza planilla_lineas directamente para efecto inmediato
 *
 * QUITAR (RRHH=0, SIS=1):
 *   - UPDATE planilla_movimientos SET estado='anulado' WHERE tipo IN ('asueto','asueto_manual')
 *   - El fingerprint anulado previene que se recree en próximo recalculate
 *   - Actualiza planilla_lineas directamente para efecto inmediato
 *   - 2557 (alias RRHH 2556): también anula movimientos de nocturnidad
 *
 * Uso:
 *   node database/ajuste_q2_nov_mov_asueto.js         → dry-run
 *   node database/ajuste_q2_nov_mov_asueto.js --apply → aplica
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

// RRHH=1, SIS=0 → añadir asueto_manual
const CODIGOS_ANADIR = [
  '1908','2093','2478','2316','2542','2198',
  '2230','2278','2540','1909','2140','2231',
  '2490','1765','2694','2700','2114',
];
// RRHH=0, SIS=1 → anular asueto automático
const CODIGOS_QUITAR = [
  '2538','1567','1297','1680','2169',
  '2249','2255','1824',
  '2557', // alias RRHH 2556 — también nocturnidad
];

const ALIAS_DB_TO_RRHH = { '2557': '2556' };
const CODIGOS_TARGET = [...CODIGOS_ANADIR, ...CODIGOS_QUITAR];

const R = { COD: 0, HRS_FER_CNT: 9, LIQUIDO: 41 };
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
    rrhhMap[cod] = { fer: n(row[R.HRS_FER_CNT]) > 0 ? 1 : 0, liquido: n(row[R.LIQUIDO]) };
  }

  const pgCore = new Client(cfgCore);
  const pgRrhh = new Client(cfgRrhh);
  await pgCore.connect();
  await pgRrhh.connect();

  console.log(`\n=== AJUSTE MOVIMIENTOS ASUETO Q2 NOV 2026 — planilla_id=${PLANILLA_ID} ===`);
  console.log(`Modo: ${apply ? '⚡ APLICANDO' : '👁 SOLO LECTURA'}\n`);

  // Obtener empleados de Core DB
  const empR = await pgCore.query(
    `SELECT id, codigo, salario_base FROM empleados WHERE codigo = ANY($1::text[])`,
    [CODIGOS_TARGET]
  );
  const empMap = {}; // codigo → {id, salario_base}
  empR.rows.forEach(r => { empMap[r.codigo] = { id: r.id, salBase: parseFloat(r.salario_base || 0) }; });

  // Obtener líneas activas de RRHH DB
  const empIds = empR.rows.map(r => r.id);
  const lineasR = await pgRrhh.query(
    `SELECT pl.empleado_id, e.codigo, pl.dias_asueto, pl.salario_asueto,
            pl.horas_nocturnas, pl.monto_nocturnidades, pl.salario_neto
     FROM planilla_lineas pl
     JOIN empleados e ON e.id = pl.empleado_id
     WHERE pl.planilla_id=$1 AND pl.empleado_id=ANY($2::int[]) AND pl.estado='activo'
     ORDER BY e.codigo`,
    [PLANILLA_ID, empIds]
  );

  // Obtener movimientos activos de asueto/nocturnidad de RRHH DB (por empleado_id en planilla)
  const movsR = await pgRrhh.query(
    `SELECT id, empleado_id, tipo, concepto, monto, dias, estado
     FROM planilla_movimientos
     WHERE planilla_id=$1 AND empleado_id=ANY($2::int[])
       AND tipo IN ('asueto','asueto_manual','nocturnidad')
       AND estado='activo'`,
    [PLANILLA_ID, empIds]
  );
  const movsMap = {}; // empleado_id → [{id, tipo, monto, dias}]
  movsR.rows.forEach(m => {
    if (!movsMap[m.empleado_id]) movsMap[m.empleado_id] = [];
    movsMap[m.empleado_id].push(m);
  });

  let cambios = 0;
  for (const linea of lineasR.rows) {
    const rrhhCod = ALIAS_DB_TO_RRHH[linea.codigo] || linea.codigo;
    const rrhh = rrhhMap[rrhhCod];
    if (!rrhh) { console.log(`  ⚠️  ${linea.codigo} no en Excel RRHH`); continue; }

    const dbFer  = parseInt(linea.dias_asueto) > 0 ? 1 : 0;
    const dbNeto = parseFloat(linea.salario_neto || 0);
    const rrhhFer   = rrhh.fer;
    const rrhhNeto  = rrhh.liquido;
    const isAnadir  = CODIGOS_ANADIR.includes(linea.codigo);
    const isQuitar  = CODIGOS_QUITAR.includes(linea.codigo);

    if (dbFer === rrhhFer && Math.abs(dbNeto - rrhhNeto) < 0.05) {
      console.log(`  ${linea.codigo.padStart(4)}  ✓ ya ok`);
      continue;
    }

    const empCore = empMap[linea.codigo];
    if (!empCore) { console.log(`  ⚠️  ${linea.codigo} no en Core DB`); continue; }

    cambios++;
    const movs = movsMap[linea.empleado_id] || [];

    if (isAnadir) {
      // Calcular monto bruto del asueto: salBase / 30
      const salBase = empCore.salBase;
      const montoAsueto = Math.round((salBase / 30) * 100) / 100;

      // Verificar si ya existe un asueto_manual
      const yaExiste = movs.some(m => m.tipo === 'asueto_manual');

      console.log(`  ${linea.codigo.padStart(4)}  AÑADIR asueto_manual: monto=$${montoAsueto.toFixed(2)}  neto=$${dbNeto.toFixed(2)}→$${rrhhNeto.toFixed(2)}${yaExiste ? ' [ya existe mov, solo update linea]' : ''}`);

      if (apply) {
        if (!yaExiste) {
          await pgRrhh.query(
            `INSERT INTO planilla_movimientos
             (planilla_id, empleado_id, tipo, concepto, dias, monto, estado, created_at, updated_at)
             VALUES ($1,$2,'asueto_manual','Asueto trabajado',1,$3,'activo',now(),now())`,
            [PLANILLA_ID, linea.empleado_id, montoAsueto]
          );
        }
        // Actualizar planilla_lineas para efecto inmediato
        await pgRrhh.query(
          `UPDATE planilla_lineas SET dias_asueto=1, salario_asueto=$1, salario_neto=$2, updated_at=now()
           WHERE planilla_id=$3 AND empleado_id=$4 AND estado='activo'`,
          [montoAsueto, rrhhNeto, PLANILLA_ID, linea.empleado_id]
        );
        console.log(`    ✓ mov insertado + linea actualizada`);
      }

    } else if (isQuitar) {
      // Anular todos los movimientos de asueto activos
      const asuetoMovs = movs.filter(m => m.tipo === 'asueto' || m.tipo === 'asueto_manual');
      const noctMovs   = linea.codigo === '2557' ? movs.filter(m => m.tipo === 'nocturnidad') : [];

      console.log(`  ${linea.codigo.padStart(4)}  QUITAR: ${asuetoMovs.length} mov asueto${linea.codigo === '2557' ? ` + ${noctMovs.length} mov noct` : ''}  neto=$${dbNeto.toFixed(2)}→$${rrhhNeto.toFixed(2)}`);

      if (apply) {
        // Anular movimientos de asueto
        for (const m of asuetoMovs) {
          await pgRrhh.query(
            `UPDATE planilla_movimientos SET estado='anulado', updated_at=now() WHERE id=$1`,
            [m.id]
          );
          console.log(`    ✓ anulado mov id=${m.id} tipo=${m.tipo} monto=$${parseFloat(m.monto).toFixed(2)}`);
        }
        // 2557: anular nocturnidad también
        for (const m of noctMovs) {
          await pgRrhh.query(
            `UPDATE planilla_movimientos SET estado='anulado', updated_at=now() WHERE id=$1`,
            [m.id]
          );
          console.log(`    ✓ anulado mov noct id=${m.id} monto=$${parseFloat(m.monto).toFixed(2)}`);
        }
        // Actualizar planilla_lineas para efecto inmediato
        if (linea.codigo === '2557') {
          await pgRrhh.query(
            `UPDATE planilla_lineas SET dias_asueto=0, salario_asueto=0,
             horas_nocturnas=0, monto_nocturnidades=0, salario_neto=$1, updated_at=now()
             WHERE planilla_id=$2 AND empleado_id=$3 AND estado='activo'`,
            [rrhhNeto, PLANILLA_ID, linea.empleado_id]
          );
        } else {
          await pgRrhh.query(
            `UPDATE planilla_lineas SET dias_asueto=0, salario_asueto=0, salario_neto=$1, updated_at=now()
             WHERE planilla_id=$2 AND empleado_id=$3 AND estado='activo'`,
            [rrhhNeto, PLANILLA_ID, linea.empleado_id]
          );
        }
        console.log(`    ✓ linea actualizada`);
      }
    }
  }

  console.log(`\n${'═'.repeat(55)}`);
  if (!apply) {
    console.log(`⚠️  ${cambios} cambios pendientes. Pasa --apply para ejecutar.`);
    console.log('   Este script modifica planilla_movimientos → sobrevive recalculate.');
  } else {
    console.log(`✅ ${cambios} empleados ajustados vía planilla_movimientos.`);
    console.log('   Los cambios de asueto sobrevivirán el próximo recalculate.');
  }

  await pgCore.end();
  await pgRrhh.end();
}
main().catch(e => { console.error('ERROR:', e.message); process.exit(1); });
