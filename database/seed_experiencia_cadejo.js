/**
 * seed_experiencia_cadejo.js
 * Crea/actualiza el registro de experiencia laboral Cadejo para todos los
 * empleados activos que no lo tengan todavía.
 * No requiere conexión a Brilo — solo usa core_db y rrhh_db.
 *
 * Uso: node database/seed_experiencia_cadejo.js [--dry-run]
 */
require('dotenv').config({ path: require('path').join(__dirname, '..', '.env') });
const { Pool } = require('pg');

const DRY_RUN = process.argv.includes('--dry-run');
const NOW = new Date();

const pgCore = new Pool({
  host:     process.env.DB_HOST,
  port:     Number(process.env.DB_PORT) || 5432,
  database: process.env.DB_DATABASE || 'core_db',
  user:     process.env.DB_USERNAME,
  password: process.env.DB_PASSWORD,
  ssl: { rejectUnauthorized: false },
});
const pgRrhh = new Pool({
  host:     process.env.DB_HOST_RRHH || process.env.DB_HOST,
  port:     Number(process.env.DB_PORT_RRHH || process.env.DB_PORT) || 5432,
  database: process.env.DB_DATABASE_RRHH || 'rrhh_db',
  user:     process.env.DB_USERNAME_RRHH || process.env.DB_USERNAME,
  password: process.env.DB_PASSWORD_RRHH || process.env.DB_PASSWORD,
  ssl: { rejectUnauthorized: false },
});

function log(msg) { console.log(`[${new Date().toISOString()}] ${msg}`); }

async function run() {
  if (DRY_RUN) log('=== DRY-RUN ===');

  // Empleados activos con cargo y fecha de ingreso
  const { rows: emps } = await pgCore.query(`
    SELECT e.id, e.fecha_ingreso, c.nombre AS cargo
    FROM empleados e
    LEFT JOIN cargos c ON c.id = e.cargo_id
    WHERE e.activo = true AND e.fecha_ingreso IS NOT NULL
    ORDER BY e.id
  `);
  log(`Empleados activos con fecha_ingreso: ${emps.length}`);

  // Asegurar columna es_cadejo
  if (!DRY_RUN) {
    await pgRrhh.query(`
      ALTER TABLE expediente_experiencia_laboral
        ADD COLUMN IF NOT EXISTS es_cadejo BOOLEAN NOT NULL DEFAULT false
    `);
  }

  // Cargar registros Cadejo existentes
  let existRows = [];
  try {
    const { rows } = await pgRrhh.query(`
      SELECT id, empleado_id, cargo, es_cadejo
      FROM expediente_experiencia_laboral
      WHERE es_cadejo = true OR empresa ILIKE '%cadejo brewing%'
    `);
    existRows = rows;
  } catch {
    const { rows } = await pgRrhh.query(`
      SELECT id, empleado_id, cargo
      FROM expediente_experiencia_laboral
      WHERE empresa ILIKE '%cadejo brewing%'
    `);
    existRows = rows.map(r => ({ ...r, es_cadejo: true }));
  }
  const byEmpId = Object.fromEntries(existRows.map(r => [r.empleado_id, r]));
  log(`Registros Cadejo existentes en rrhh_db: ${existRows.length}`);

  let ins = 0, upd = 0, noChange = 0;
  for (const emp of emps) {
    const cargo    = (emp.cargo || 'Colaborador').substring(0, 150);
    const fechaIng = new Date(emp.fecha_ingreso).toISOString().slice(0, 10);
    const existing = byEmpId[emp.id];

    if (!existing) {
      if (!DRY_RUN) await pgRrhh.query(
        `INSERT INTO expediente_experiencia_laboral
           (empleado_id, empresa, cargo, fecha_inicio, es_actual, pais, es_cadejo, created_at, updated_at)
         VALUES ($1, 'Cadejo Brewing Company', $2, $3, true, 'El Salvador', true, $4, $4)
         ON CONFLICT DO NOTHING`,
        [emp.id, cargo, fechaIng, NOW]
      );
      log(`  INSERT emp_id=${emp.id} cargo="${cargo}"`);
      ins++;
    } else if (!existing.es_cadejo || existing.cargo !== cargo) {
      if (!DRY_RUN) await pgRrhh.query(
        `UPDATE expediente_experiencia_laboral
            SET cargo = $1, es_cadejo = true, updated_at = $2
          WHERE id = $3`,
        [cargo, NOW, existing.id]
      );
      log(`  UPDATE id=${existing.id} emp_id=${emp.id} cargo="${cargo}"`);
      upd++;
    } else {
      noChange++;
    }
  }

  log('');
  log('═══════════════════════════════════════════');
  log(`Insertados : ${ins}`);
  log(`Actualizados: ${upd}`);
  log(`Sin cambio : ${noChange}`);
  if (DRY_RUN) log('(dry-run — sin cambios reales)');
  log('═══════════════════════════════════════════');

  await pgCore.end();
  await pgRrhh.end();
}

run().catch(e => { console.error('ERROR:', e.message); process.exit(1); });
