/**
 * comp_excels_q2nov.js
 * Compara dos excels directamente:
 *   - RRHH:    PLANILLA DE SALARIOS 2QNOVIEMBRE2026.xlsx  (lo que quiere RRHH)
 *   - SISTEMA: reporte_quincenal_Q2_Noviembre_2026 (12).xlsx (lo que tiene el sistema)
 *
 * Uso: node database/comp_excels_q2nov.js
 */
const XLSX = require('xlsx');
const fs   = require('fs');

const FILE_RRHH = 'C:\\Users\\administrator\\Downloads\\PLANILLA DE SALARIOS 2QNOVIEMBRE2026.xlsx';
const FILE_SIS  = 'C:\\Users\\administrator\\Downloads\\reporte_quincenal_Q2_Noviembre_2026 (10).xlsx';
const TOL = 0.05;
const n = v => (v === null || v === '' || v === undefined) ? 0 : parseFloat(v) || 0;

// ── RRHH (PLANILLA DE SALARIOS) — fila 0 header, datos desde fila 1 ──
const RRHH = {
  COD: 0, NOMBRES: 1, APELLIDOS: 2, DIAS_LAB: 5,
  HRS_EXT_CNT: 7, HRS_NOCT_CNT: 8, HRS_FER_CNT: 9,
  SAL_PROP: 10, VACACIONES: 12,
  HRS_EXT_USD: 13, HRS_NOCT_USD: 14,
  LIQUIDO: 41,
};

// ── SISTEMA (reporte_quincenal) — header fila 4, datos desde fila 5 ──
const SIS = {
  COD: 0, APELLIDOS: 1, NOMBRES: 2, DIAS_LAB: 5,
  SAL_PROP: 8, DIAS_ASUETO: 9,
  HRS_EXT_CNT: 12, HRS_EXT_USD: 13,
  HRS_NOCT_CNT: 14, HRS_NOCT_USD: 15,
  VACACIONES: 18, LIQUIDO: 38,
};

function readRrhh() {
  const wb  = XLSX.readFile(FILE_RRHH, { raw: true });
  const ws  = wb.Sheets['Sheet1'] || wb.Sheets[wb.SheetNames[0]];
  const raw = XLSX.utils.sheet_to_json(ws, { header: 1, defval: null, raw: true });
  const map = {};
  for (let i = 1; i < raw.length; i++) {
    const row = raw[i];
    if (!row || !row[RRHH.COD]) continue;
    const cod = String(row[RRHH.COD]).trim();
    if (!cod || isNaN(parseInt(cod)) || cod.toUpperCase().includes('TOTAL')) continue;
    map[cod] = {
      nombre:  `${String(row[RRHH.APELLIDOS]||'').trim()} ${String(row[RRHH.NOMBRES]||'').trim()}`,
      dias:    n(row[RRHH.DIAS_LAB]),
      salProp: n(row[RRHH.SAL_PROP]),
      he:      n(row[RRHH.HRS_EXT_CNT]),
      heUsd:   n(row[RRHH.HRS_EXT_USD]),
      noct:    n(row[RRHH.HRS_NOCT_CNT]),
      noctUsd: n(row[RRHH.HRS_NOCT_USD]),
      fer:     n(row[RRHH.HRS_FER_CNT]) > 0 ? 1 : 0,
      vac:     n(row[RRHH.VACACIONES]),
      liquido: n(row[RRHH.LIQUIDO]),
    };
  }
  return map;
}

function readSis() {
  const wb  = XLSX.readFile(FILE_SIS, { raw: true });
  const ws  = wb.Sheets['Planilla'] || wb.Sheets[wb.SheetNames[0]];
  const raw = XLSX.utils.sheet_to_json(ws, { header: 1, defval: null, raw: true });
  const map = {};
  for (let i = 5; i < raw.length; i++) {  // datos desde fila 5
    const row = raw[i];
    if (!row || !row[SIS.COD]) continue;
    const cod = String(row[SIS.COD]).trim();
    if (!cod || isNaN(parseInt(cod)) || cod.toUpperCase().includes('TOTAL')) continue;
    map[cod] = {
      nombre:  `${String(row[SIS.APELLIDOS]||'').trim()} ${String(row[SIS.NOMBRES]||'').trim()}`,
      dias:    n(row[SIS.DIAS_LAB]),
      salProp: n(row[SIS.SAL_PROP]),
      he:      n(row[SIS.HRS_EXT_CNT]),
      heUsd:   n(row[SIS.HRS_EXT_USD]),
      noct:    n(row[SIS.HRS_NOCT_CNT]),
      noctUsd: n(row[SIS.HRS_NOCT_USD]),
      fer:     n(row[SIS.DIAS_ASUETO]) > 0 ? 1 : 0,
      vac:     n(row[SIS.VACACIONES]),
      liquido: n(row[SIS.LIQUIDO]),
    };
  }
  return map;
}

function main() {
  const rrhhMap = readRrhh();
  const sisMap  = readSis();

  console.log(`RRHH empleados: ${Object.keys(rrhhMap).length}`);
  console.log(`SIS  empleados: ${Object.keys(sisMap).length}`);

  let total = 0, match = 0, mismatch = 0, noEnSis = 0;
  const diffs = [];
  const fields = ['dias','salProp','he','noct','fer','vac','heUsd','noctUsd','liquido'];

  for (const [cod, r] of Object.entries(rrhhMap)) {
    const s = sisMap[cod];
    if (!s) { noEnSis++; continue; }
    total++;

    const empDiffs = [];
    for (const f of fields) {
      if (Math.abs(r[f] - s[f]) > TOL) {
        empDiffs.push(`${f}: RRHH=${r[f].toFixed(2)} SIS=${s[f].toFixed(2)} (Δ${(r[f]-s[f]).toFixed(2)})`);
      }
    }

    if (empDiffs.length === 0) {
      match++;
    } else {
      mismatch++;
      diffs.push({ cod, nombre: r.nombre, empDiffs, liquido_diff: r.liquido - s.liquido });
    }
  }

  const pct = total > 0 ? ((match / total) * 100).toFixed(1) : '0.0';
  console.log(`\n${'═'.repeat(70)}`);
  console.log(`COMPARACIÓN EXCEL vs EXCEL — Q2 NOVIEMBRE 2026`);
  console.log(`${'─'.repeat(70)}`);
  console.log(`Total comparados : ${total}`);
  console.log(`✅ Exactos       : ${match}  (${pct}%)`);
  console.log(`❌ Con diffs     : ${mismatch}`);
  console.log(`⚠️  Sin en SIS   : ${noEnSis}`);
  console.log(`${'═'.repeat(70)}`);

  if (diffs.length > 0) {
    diffs.sort((a, b) => Math.abs(b.liquido_diff) - Math.abs(a.liquido_diff));
    console.log(`\n── Empleados con diferencias ──`);
    for (const d of diffs) {
      console.log(`\n  ${d.cod} ${d.nombre}`);
      d.empDiffs.forEach(df => console.log(`    ${df}`));
    }
  }

  fs.writeFileSync(
    require('path').join(__dirname, 'comp_excels_resultado.txt'),
    [
      `COMPARACIÓN EXCEL vs EXCEL Q2 NOV 2026 — ${new Date().toLocaleString()}`,
      `Total: ${total}  Match: ${match} (${pct}%)  Diffs: ${mismatch}  SinSIS: ${noEnSis}`,
      '',
      ...diffs.map(d => `${d.cod} ${d.nombre}\n  ${d.empDiffs.join('\n  ')}`),
    ].join('\n')
  );
  console.log(`\nResultado guardado en database/comp_excels_resultado.txt`);
}

main();
