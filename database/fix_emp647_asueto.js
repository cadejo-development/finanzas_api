/**
 * fix_emp647_asueto.js
 * Fix directo para empleado_id=647 (García Ramírez Enrique, código DB=2557 / RRHH=2556)
 * Quitar asueto y nocturnidad. RRHH Excel liquido=183.45
 */
require('dotenv').config({ path: require('path').join(__dirname, '..', '.env') });
const { Client } = require('pg');

const PLANILLA_ID = 11;
const EMPLEADO_ID = 647;
const RRHH_LIQUIDO = 183.45;

const cfgRrhh = {
  host: process.env.DB_HOST_RRHH || process.env.DB_HOST, port: 5432,
  database: process.env.DB_DATABASE_RRHH || 'rrhh_db',
  user: process.env.DB_USERNAME_RRHH || process.env.DB_USERNAME,
  password: process.env.DB_PASSWORD_RRHH || process.env.DB_PASSWORD,
  ssl: { rejectUnauthorized: false },
};

async function main() {
  const apply = process.argv.includes('--apply');
  const pgR = new Client(cfgRrhh);
  await pgR.connect();

  const r = await pgR.query(
    `SELECT empleado_id, dias_asueto, salario_asueto, horas_nocturnas, monto_nocturnidades, salario_neto
     FROM planilla_lineas WHERE planilla_id=$1 AND empleado_id=$2 AND estado='activo'`,
    [PLANILLA_ID, EMPLEADO_ID]
  );

  if (r.rows.length === 0) {
    console.log(`No se encontró línea para empleado_id=${EMPLEADO_ID}`);
    await pgR.end(); return;
  }

  const l = r.rows[0];
  console.log('Actual:', JSON.stringify(l));
  console.log(`Plan: dias_asueto=0, salario_asueto=0, horas_nocturnas=0, monto_nocturnidades=0, salario_neto=${RRHH_LIQUIDO}`);

  if (!apply) {
    console.log('Dry-run. Pasa --apply para ejecutar.');
    await pgR.end(); return;
  }

  await pgR.query(
    `UPDATE planilla_lineas
     SET dias_asueto=0, salario_asueto=0,
         horas_nocturnas=0, monto_nocturnidades=0,
         salario_neto=$1, updated_at=now()
     WHERE planilla_id=$2 AND empleado_id=$3 AND estado='activo'`,
    [RRHH_LIQUIDO, PLANILLA_ID, EMPLEADO_ID]
  );
  console.log('✓ Aplicado');
  await pgR.end();
}
main().catch(e => console.error(e.message));
