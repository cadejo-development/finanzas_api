/**
 * check_odd_pgsql.js
 * Verifica en PostgreSQL:
 *  1. AFP/IPSFA de empleados relevantes (expediente_documentos)
 *  2. ODD activas existentes de los empleados con diferencias en Excel
 *  3. Acreedores disponibles en el sistema
 *  4. Estados de orden de descuento
 */
require('dotenv').config({ path: require('path').join(__dirname, '..', '.env') });
const { Pool } = require('pg');

const pgCore = new Pool({
  host: process.env.DB_HOST, port: Number(process.env.DB_PORT) || 5432,
  database: process.env.DB_DATABASE, user: process.env.DB_USERNAME,
  password: process.env.DB_PASSWORD, ssl: { rejectUnauthorized: false },
});
const pgRrhh = new Pool({
  host: process.env.DB_HOST_RRHH || process.env.DB_HOST,
  port: Number(process.env.DB_PORT_RRHH || process.env.DB_PORT) || 5432,
  database: 'rrhh_db',
  user: process.env.DB_USERNAME_RRHH || process.env.DB_USERNAME,
  password: process.env.DB_PASSWORD_RRHH || process.env.DB_PASSWORD,
  ssl: { rejectUnauthorized: false },
});

function sep(t) { console.log(`\n${'═'.repeat(60)}\n  ${t}\n${'═'.repeat(60)}`); }

const CODIGOS = ['1020','1027','1773','1810','2181','2253','2556','2563','2597','2631','1083'];

async function run() {
  // Obtener emp_ids por código
  const { rows: emps } = await pgCore.query(`
    SELECT e.id, e.codigo, e.nombres, e.apellidos
    FROM empleados e
    WHERE e.codigo = ANY($1)
    ORDER BY e.codigo::int
  `, [CODIGOS]);

  sep('1. Empleados en core_db');
  emps.forEach(e => console.log(`  cod=${e.codigo}  emp_id=${e.id}  ${e.apellidos}, ${e.nombres}`));

  const empIds = emps.map(e => e.id);
  const codigoToId = Object.fromEntries(emps.map(e => [e.codigo, e.id]));
  const idToNombre = Object.fromEntries(emps.map(e => [e.id, `${e.apellidos}, ${e.nombres} (cod ${e.codigo})`]));

  // ── AFP/IPSFA desde expediente_documentos ──────────────────────────────────
  sep('2. AFP/IPSFA en expediente_documentos');
  const { rows: docs } = await pgRrhh.query(`
    SELECT ed.empleado_id, ed.tipo, ed.entidad_emisora, ed.numero, ed.notas
    FROM expediente_documentos ed
    WHERE ed.empleado_id = ANY($1)
      AND ed.tipo = 'afp'
    ORDER BY ed.empleado_id
  `, [empIds]);
  if (docs.length === 0) {
    console.log('  (ningún registro AFP para estos empleados)');
  }
  docs.forEach(d =>
    console.log(`  emp_id=${d.empleado_id} [${idToNombre[d.empleado_id]}]`)
    + console.log(`    tipo=${d.tipo}  entidad=${d.entidad_emisora}  num=${d.numero}  notas=${d.notas}`)
  );

  // ── ODD activas existentes ──────────────────────────────────────────────────
  sep('3. ODD activas de los empleados');
  const { rows: odds } = await pgCore.query(`
    SELECT od.id, od.empleado_id, a.nombre as acreedor,
           od.monto_q1, od.monto_q2, od.referencia,
           od.fecha_inicio::text, od.fecha_fin::text,
           e2.nombre as estado
    FROM ordenes_descuento od
    JOIN acreedores a ON a.id = od.acreedor_id
    JOIN estados_orden_descuento e2 ON e2.id = od.estado_id
    WHERE od.empleado_id = ANY($1)
    ORDER BY od.empleado_id, od.id
  `, [empIds]);
  if (odds.length === 0) {
    console.log('  (ninguna ODD para estos empleados)');
  }
  odds.forEach(o =>
    console.log(`  emp_id=${o.empleado_id} [${idToNombre[o.empleado_id]}]  ODD#${o.id}  acreedor=${o.acreedor}  q1=$${o.monto_q1}  q2=$${o.monto_q2}  estado=${o.estado}  fin=${o.fecha_fin||'indefinida'}`)
  );

  // ── Acreedores disponibles ──────────────────────────────────────────────────
  sep('4. Acreedores disponibles');
  const { rows: acreedores } = await pgCore.query(`
    SELECT id, nombre, activo FROM acreedores ORDER BY nombre
  `);
  acreedores.forEach(a => console.log(`  id=${a.id}  ${a.nombre}  activo=${a.activo}`));

  // ── Estados ODD ─────────────────────────────────────────────────────────────
  sep('5. Estados de orden de descuento');
  const { rows: estados } = await pgCore.query(`
    SELECT id, nombre FROM estados_orden_descuento ORDER BY id
  `);
  estados.forEach(e => console.log(`  id=${e.id}  ${e.nombre}`));

  await pgCore.end();
  await pgRrhh.end();
}

run().catch(e => { console.error('ERROR:', e.message); process.exit(1); });
