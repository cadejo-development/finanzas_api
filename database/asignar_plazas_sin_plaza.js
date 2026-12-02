/**
 * asignar_plazas_sin_plaza.js
 *
 * One-time: asigna plaza_id a empleados activos que no tienen plaza válida.
 * Match por nombre de cargo + departamento_id (tolerante a cargo_id duplicados).
 * Registra en plaza_historial con motivo='asignacion_automatica'.
 *
 * Uso:
 *   node database/asignar_plazas_sin_plaza.js           (aplica cambios)
 *   node database/asignar_plazas_sin_plaza.js --dry-run (solo muestra, no escribe)
 */
require('dotenv').config({ path: require('path').join(__dirname, '..', '.env') });
const { Client } = require('pg');

const DRY_RUN = process.argv.includes('--dry-run');
const SSL = { rejectUnauthorized: false };
const CFG = {
  host: process.env.DB_HOST, port: parseInt(process.env.DB_PORT || '5432'),
  database: process.env.DB_DATABASE, user: process.env.DB_USERNAME,
  password: process.env.DB_PASSWORD, ssl: SSL,
};

function fmtDate(d) {
  if (!d) return null;
  if (d instanceof Date) return d.toISOString().split('T')[0];
  return String(d).split('T')[0];
}

async function main() {
  const db = new Client(CFG);
  await db.connect();
  console.log(`Conectado a ${CFG.database}${DRY_RUN ? ' (DRY-RUN)' : ''}\n`);

  // Empleados activos sin plaza válida en su departamento
  const { rows: sinPlaza } = await db.query(`
    SELECT e.id AS emp_id, e.departamento_id, e.fecha_ingreso,
           e.nombres, e.apellidos, e.codigo,
           cg.nombre AS cargo_nombre,
           d.nombre  AS dept_nombre
    FROM empleados e
    JOIN cargos        cg ON cg.id = e.cargo_id
    JOIN departamentos d  ON d.id  = e.departamento_id
    WHERE e.activo = true
      AND e.departamento_id IS NOT NULL
      AND (
        e.plaza_id IS NULL
        OR NOT EXISTS (
          SELECT 1 FROM plazas p
          WHERE p.id = e.plaza_id AND p.activo = true
            AND p.departamento_id = e.departamento_id
        )
      )
    ORDER BY d.nombre, cg.nombre, e.codigo
  `);

  console.log(`Empleados sin plaza válida: ${sinPlaza.length}`);
  if (sinPlaza.length === 0) { await db.end(); return; }

  // Resumen por departamento
  const byDept = {};
  for (const e of sinPlaza) {
    byDept[e.dept_nombre] = (byDept[e.dept_nombre] || 0) + 1;
  }
  for (const [d, n] of Object.entries(byDept)) console.log(`  ${d}: ${n}`);
  console.log();

  let asignadas = 0, sinPlazaDisponible = 0;

  for (const emp of sinPlaza) {
    // Buscar plaza vacante en mismo dept con mismo nombre de cargo
    const { rows: candidatas } = await db.query(`
      SELECT p.id
      FROM plazas p
      JOIN cargos cg ON cg.id = p.cargo_id
      WHERE p.departamento_id = $1
        AND cg.nombre = $2
        AND p.activo = true
        AND NOT EXISTS (
          SELECT 1 FROM empleados e2
          WHERE e2.plaza_id = p.id AND e2.activo = true
        )
      ORDER BY p.id
      LIMIT 1
    `, [emp.departamento_id, emp.cargo_nombre]);

    if (candidatas.length === 0) {
      sinPlazaDisponible++;
      console.log(`  SIN PLAZA: ${emp.codigo} ${emp.nombres} ${emp.apellidos} → ${emp.dept_nombre} / ${emp.cargo_nombre}`);
      continue;
    }

    const plazaId = candidatas[0].id;
    const fi = fmtDate(emp.fecha_ingreso);

    if (!DRY_RUN) {
      await db.query(
        `UPDATE empleados SET plaza_id = $1, updated_at = NOW() WHERE id = $2`,
        [plazaId, emp.emp_id]
      );
      await db.query(`
        INSERT INTO plaza_historial
          (plaza_id, empleado_id, motivo_entrada, fecha_inicio, aud_usuario, created_at, updated_at)
        VALUES ($1, $2, 'asignacion_automatica', COALESCE($3::date, CURRENT_DATE), 'asignar_plazas_sin_plaza.js', NOW(), NOW())
        ON CONFLICT DO NOTHING
      `, [plazaId, emp.emp_id, fi]);
      asignadas++;
      console.log(`  OK: ${emp.codigo} ${emp.nombres} ${emp.apellidos} → plaza ${plazaId} (${emp.dept_nombre} / ${emp.cargo_nombre})`);
    } else {
      asignadas++;
      console.log(`  [DRY] ${emp.codigo} ${emp.nombres} ${emp.apellidos} → plaza ${plazaId} (${emp.dept_nombre} / ${emp.cargo_nombre})`);
    }
  }

  console.log(`\n${DRY_RUN ? '[DRY-RUN] ' : ''}Resultado:`);
  console.log(`  Asignadas: ${asignadas}`);
  console.log(`  Sin plaza disponible: ${sinPlazaDisponible}`);

  await db.end();
}
main().catch(e => { console.error('ERROR:', e.message); process.exit(1); });
