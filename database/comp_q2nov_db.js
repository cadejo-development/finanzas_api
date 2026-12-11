/**
 * comp_q2nov_db.js — Comparación Q2 Noviembre 2026
 * Lee RRHH desde Excel y compara contra planilla_lineas en DB (planilla_id=11).
 * No necesita exportar el reporte del sistema.
 *
 * Uso: node database/comp_q2nov_db.js
 */
require('dotenv').config({ path: require('path').join(__dirname, '..', '.env') });
const XLSX = require('xlsx');
const { Client } = require('pg');
const fs = require('fs');

const PLANILLA_ID = 11;
const RRHH_FILE  = 'C:\\Users\\administrator\\Downloads\\PLANILLA DE SALARIOS 2QNOVIEMBRE2026.xlsx';
const TOL = 0.05; // centavos de tolerancia

const cfgCore = {
  host: process.env.DB_HOST, port: 5432,
  database: process.env.DB_DATABASE, user: process.env.DB_USERNAME,
  password: process.env.DB_PASSWORD, ssl: { rejectUnauthorized: false },
};
const cfgRrhh = {
  host: process.env.DB_HOST_RRHH ?? process.env.DB_HOST, port: 5432,
  database: process.env.DB_DATABASE_RRHH ?? 'rrhh_db',
  user: process.env.DB_USERNAME_RRHH ?? process.env.DB_USERNAME,
  password: process.env.DB_PASSWORD_RRHH ?? process.env.DB_PASSWORD,
  ssl: { rejectUnauthorized: false },
};

const n = v => (v === null || v === '' || v === undefined) ? 0 : parseFloat(v) || 0;

// Índices RRHH
const R = {
  COD:0, NOMBRES:1, APELLIDOS:2, DIAS_LAB:5, HRS_EXT_CNT:7, HRS_NOCT_CNT:8,
  HRS_FER_CNT:9, SAL_PROP:10, VACACIONES:12,
  HRS_EXT_USD:13, HRS_NOCT_USD:14, HRS_FER_USD:15,
  TOT_ING:16, ISSS_EMP:17, AFP_CRECER:18, AFP_CONFIA:19, RENTA:22,
  TOT_DESC:36, LIQUIDO:41,
};

async function main() {
  // Leer Excel RRHH
  const wb = XLSX.readFile(RRHH_FILE, { raw: true });
  const ws = wb.Sheets['Sheet1'] || wb.Sheets[wb.SheetNames[0]];
  const raw = XLSX.utils.sheet_to_json(ws, { header: 1, defval: null, raw: true });

  // Fila 0 = header, skip. Datos desde fila 1
  const rrhhData = [];
  for (let i = 1; i < raw.length; i++) {
    const row = raw[i];
    if (!row || !row[R.COD]) continue;
    const cod = String(row[R.COD]).trim();
    if (!cod || cod === 'CODIGO' || cod.toUpperCase().includes('TOTAL')) continue;
    rrhhData.push({ row, cod });
  }
  console.log(`RRHH empleados encontrados: ${rrhhData.length}`);

  const pgCore = new Client(cfgCore);
  const pgRrhh = new Client(cfgRrhh);
  await pgCore.connect();
  await pgRrhh.connect();

  // Cargar todos los empleados (código → id)
  const empR = await pgCore.query(
    `SELECT id, codigo FROM empleados WHERE codigo = ANY($1::text[])`,
    [rrhhData.map(d => d.cod)]
  );
  const empMap = {};
  empR.rows.forEach(r => { empMap[r.codigo] = r.id; });

  // Cargar planilla_lineas
  const lineasR = await pgRrhh.query(
    `SELECT empleado_id, dias_laborados, salario_proporcional,
            horas_extras, monto_horas_extras, horas_nocturnas, monto_nocturnidades,
            dias_asueto, salario_asueto, vacaciones, bonificaciones,
            afp_empleado, isss_empleado, renta, otros_descuentos,
            total_descuentos_empleado, salario_neto
     FROM planilla_lineas WHERE planilla_id=$1 AND estado='activo'`,
    [PLANILLA_ID]
  );
  const lineaMap = {};
  lineasR.rows.forEach(r => { lineaMap[r.empleado_id] = r; });

  console.log(`DB líneas activas: ${lineasR.rows.length}`);

  // Comparar
  let total = 0, match = 0, mismatch = 0, noEnSistema = 0;
  const diffs = [];

  for (const { row, cod } of rrhhData) {
    const eid = empMap[cod];
    if (!eid) { noEnSistema++; continue; }
    const l = lineaMap[eid];
    if (!l) { noEnSistema++; continue; }

    total++;

    const rrhh = {
      dias:    n(row[R.DIAS_LAB]),
      he:      n(row[R.HRS_EXT_CNT]),
      noct:    n(row[R.HRS_NOCT_CNT]),
      fer:     n(row[R.HRS_FER_CNT]) > 0 ? 1 : 0,
      vac:     n(row[R.VACACIONES]),
      salProp: n(row[R.SAL_PROP]),
      liquido: n(row[R.LIQUIDO]),
      heUsd:   n(row[R.HRS_EXT_USD]),
      noctUsd: n(row[R.HRS_NOCT_USD]),
    };

    const sis = {
      dias:    n(l.dias_laborados),
      he:      n(l.horas_extras),
      noct:    n(l.horas_nocturnas),
      fer:     n(l.dias_asueto) > 0 ? 1 : 0,
      vac:     n(l.vacaciones),
      salProp: n(l.salario_proporcional),
      liquido: n(l.salario_neto),
      heUsd:   n(l.monto_horas_extras),
      noctUsd: n(l.monto_nocturnidades),
    };

    const fields = ['dias','salProp','he','noct','fer','vac','heUsd','noctUsd','liquido'];
    const empDiffs = [];
    for (const f of fields) {
      if (Math.abs(rrhh[f] - sis[f]) > TOL) {
        empDiffs.push(`${f}: RRHH=${rrhh[f].toFixed(2)} SIS=${sis[f].toFixed(2)} (Δ${(rrhh[f]-sis[f]).toFixed(2)})`);
      }
    }

    if (empDiffs.length === 0) {
      match++;
    } else {
      mismatch++;
      const nombre = `${String(row[R.APELLIDOS]||'').trim()} ${String(row[R.NOMBRES]||'').trim()}`;
      diffs.push({ cod, nombre, empDiffs, liquido_diff: rrhh.liquido - sis.liquido });
    }
  }

  // Reporte
  const pct = total > 0 ? ((match / total) * 100).toFixed(1) : '0.0';
  console.log(`\n${'═'.repeat(70)}`);
  console.log(`RESULTADO COMPARACIÓN Q2 NOVIEMBRE 2026`);
  console.log(`${'─'.repeat(70)}`);
  console.log(`Total empleados comparados : ${total}`);
  console.log(`✅ Coinciden exactamente   : ${match}  (${pct}%)`);
  console.log(`❌ Tienen diferencias      : ${mismatch}`);
  console.log(`⚠️  No encontrados en DB   : ${noEnSistema}`);
  console.log(`${'═'.repeat(70)}`);

  if (diffs.length > 0) {
    console.log(`\n── Empleados con diferencias ──`);
    // Ordenar por magnitud de diferencia en liquido
    diffs.sort((a, b) => Math.abs(b.liquido_diff) - Math.abs(a.liquido_diff));
    for (const d of diffs) {
      console.log(`\n  ${d.cod} ${d.nombre}`);
      d.empDiffs.forEach(df => console.log(`    ${df}`));
    }
  }

  // Guardar resultado en archivo
  const lines = [
    `COMPARACIÓN Q2 NOV 2026 — ${new Date().toLocaleString()}`,
    `Total: ${total}  Match: ${match} (${pct}%)  Diffs: ${mismatch}  NoEnDB: ${noEnSistema}`,
    '',
    ...diffs.map(d => `${d.cod} ${d.nombre}\n  ${d.empDiffs.join('\n  ')}`),
  ];
  fs.writeFileSync(
    require('path').join(__dirname, 'comp_q2nov_resultado.txt'),
    lines.join('\n')
  );
  console.log(`\nResultado guardado en database/comp_q2nov_resultado.txt`);

  await pgCore.end();
  await pgRrhh.end();
}

main().catch(e => { console.error('ERROR:', e.message); process.exit(1); });
