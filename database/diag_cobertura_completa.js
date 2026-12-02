/**
 * diag_cobertura_completa.js
 * Diagnóstico profundo: empleados vs plazas por departamento.
 * Muestra qué empleados no tienen plaza autorizada y qué plazas vacantes existen.
 */
require('dotenv').config({ path: require('path').join(__dirname, '..', '.env') });
const { Client } = require('pg');
const SSL = { rejectUnauthorized: false };
const CFG = { host: process.env.DB_HOST, port: parseInt(process.env.DB_PORT||'5432'), database: process.env.DB_DATABASE, user: process.env.DB_USERNAME, password: process.env.DB_PASSWORD, ssl: SSL };

async function main() {
  const db = new Client(CFG);
  await db.connect();

  // 1. Resumen global
  const { rows: global } = await db.query(`
    SELECT
      (SELECT COUNT(*) FROM plazas WHERE activo) AS total_plazas,
      (SELECT COUNT(*) FROM plazas p WHERE p.activo AND EXISTS (SELECT 1 FROM empleados e WHERE e.plaza_id=p.id AND e.activo)) AS plazas_ocupadas,
      (SELECT COUNT(*) FROM plazas p WHERE p.activo AND NOT EXISTS (SELECT 1 FROM empleados e WHERE e.plaza_id=p.id AND e.activo)) AS plazas_vacantes,
      (SELECT COUNT(*) FROM empleados WHERE activo AND departamento_id IS NOT NULL) AS empleados_activos,
      (SELECT COUNT(*) FROM empleados e WHERE e.activo AND e.departamento_id IS NOT NULL AND (
        e.plaza_id IS NULL OR NOT EXISTS (SELECT 1 FROM plazas px WHERE px.id=e.plaza_id AND px.activo AND px.departamento_id=e.departamento_id)
      )) AS sin_plaza_valida
  `);
  console.log('=== RESUMEN GLOBAL ===');
  const g = global[0];
  console.log(`Plazas totales:   ${g.total_plazas} | Ocupadas: ${g.plazas_ocupadas} | Vacantes: ${g.plazas_vacantes}`);
  console.log(`Empleados activos: ${g.empleados_activos} | Sin plaza válida: ${g.sin_plaza_valida}`);

  // 2. Por departamento: plazas vs empleados
  const { rows: depts } = await db.query(`
    SELECT
      d.nombre AS dept,
      CASE WHEN d.nombre ILIKE 'RESTAURANTE%' THEN 'OP' ELSE 'ADM' END AS tipo,
      COUNT(DISTINCT p.id) FILTER (WHERE p.activo) AS plazas,
      COUNT(DISTINCT p.id) FILTER (WHERE p.activo AND e_p.id IS NOT NULL) AS ocupadas,
      COUNT(DISTINCT p.id) FILTER (WHERE p.activo AND e_p.id IS NULL) AS vacantes_plaza,
      COUNT(DISTINCT e.id) AS emps,
      COUNT(DISTINCT e.id) FILTER (WHERE e.plaza_id IS NULL
        OR NOT EXISTS (SELECT 1 FROM plazas px WHERE px.id=e.plaza_id AND px.activo AND px.departamento_id=e.departamento_id)
      ) AS sin_plaza
    FROM departamentos d
    LEFT JOIN plazas p     ON p.departamento_id = d.id
    LEFT JOIN empleados e_p ON e_p.plaza_id = p.id AND e_p.activo = true AND p.activo = true
    LEFT JOIN empleados e   ON e.departamento_id = d.id AND e.activo = true
    GROUP BY d.nombre
    HAVING COUNT(DISTINCT e.id) > 0 OR COUNT(DISTINCT p.id) > 0
    ORDER BY tipo, d.nombre
  `);

  console.log('\n=== POR DEPARTAMENTO ===');
  console.log('TIPO | Departamento                    | plazas | ocup | vac | emps | sin_plaza');
  console.log('-'.repeat(90));
  for (const r of depts) {
    const flag = r.sin_plaza > 0 ? ' ← EXCESO' : (r.vacantes_plaza > 0 ? ' ← VACANTE' : '');
    console.log(`${r.tipo}   | ${r.dept.padEnd(32)}| ${String(r.plazas).padStart(6)} | ${String(r.ocupadas).padStart(4)} | ${String(r.vacantes_plaza).padStart(3)} | ${String(r.emps).padStart(4)} | ${r.sin_plaza}${flag}`);
  }

  // 3. Empleados sin plaza por cargo (para saber qué plazas crear)
  const { rows: sinPlaza } = await db.query(`
    SELECT d.nombre AS dept, cg.nombre AS cargo, COUNT(*) AS cant
    FROM empleados e
    JOIN cargos cg ON cg.id = e.cargo_id
    JOIN departamentos d ON d.id = e.departamento_id
    WHERE e.activo = true AND e.departamento_id IS NOT NULL
      AND (e.plaza_id IS NULL
        OR NOT EXISTS (SELECT 1 FROM plazas p WHERE p.id=e.plaza_id AND p.activo AND p.departamento_id=e.departamento_id))
    GROUP BY d.nombre, cg.nombre
    ORDER BY d.nombre, cg.nombre
  `);

  console.log('\n=== EMPLEADOS SIN PLAZA VÁLIDA (agrupad por cargo) ===');
  console.log('Departamento                    | Cargo                          | Cant | Acción sugerida');
  console.log('-'.repeat(100));
  let lastDept = '';
  for (const r of sinPlaza) {
    const sep = r.dept !== lastDept ? ' ←nuevo dept' : '';
    lastDept = r.dept;
    // Verificar si existe plaza de ese cargo en otro dept
    const accion = 'crear plaza o ajustar dept';
    console.log(`${r.dept.padEnd(32)}| ${r.cargo.padEnd(31)}| ${String(r.cant).padStart(4)} | ${accion}`);
  }

  // 4. Plazas vacantes por departamento
  const { rows: vacantes } = await db.query(`
    SELECT d.nombre AS dept, cg.nombre AS cargo, COUNT(*) AS cant
    FROM plazas p
    JOIN cargos cg ON cg.id = p.cargo_id
    JOIN departamentos d ON d.id = p.departamento_id
    WHERE p.activo = true
      AND NOT EXISTS (SELECT 1 FROM empleados e WHERE e.plaza_id = p.id AND e.activo = true)
    GROUP BY d.nombre, cg.nombre
    ORDER BY d.nombre, cg.nombre
  `);
  console.log('\n=== PLAZAS VACANTES (sin empleado vinculado) ===');
  console.log('Departamento                    | Cargo                          | Cant');
  console.log('-'.repeat(80));
  for (const r of vacantes) {
    console.log(`${r.dept.padEnd(32)}| ${r.cargo.padEnd(31)}| ${r.cant}`);
  }

  // 5. Departamentos con empleados pero CERO plazas → requieren plazas
  const { rows: sinConfigPlazas } = await db.query(`
    SELECT d.nombre AS dept, COUNT(e.id) AS emps
    FROM departamentos d
    JOIN empleados e ON e.departamento_id = d.id AND e.activo = true
    WHERE NOT EXISTS (SELECT 1 FROM plazas p WHERE p.departamento_id = d.id AND p.activo = true)
    GROUP BY d.nombre ORDER BY d.nombre
  `);
  console.log('\n=== DEPTS CON EMPLEADOS PERO SIN PLAZAS CONFIGURADAS ===');
  for (const r of sinConfigPlazas) {
    console.log(`  ${r.dept}: ${r.emps} empleados sin ninguna plaza autorizada`);
  }

  await db.end();
}
main().catch(e => { console.error('ERROR:', e.message); process.exit(1); });
