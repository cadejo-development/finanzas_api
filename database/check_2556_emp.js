require('dotenv').config({ path: require('path').join(__dirname, '..', '.env') });
const { Client } = require('pg');

async function main() {
  const pg = new Client({
    host: process.env.DB_HOST, port: 5432,
    database: process.env.DB_DATABASE, user: process.env.DB_USERNAME,
    password: process.env.DB_PASSWORD, ssl: { rejectUnauthorized: false }
  });
  await pg.connect();

  const r = await pg.query(
    `SELECT id, codigo FROM empleados WHERE codigo IN ('2556','2557')`
  );
  console.log('Core DB resultado:', r.rows);

  const pgR = new Client({
    host: process.env.DB_HOST_RRHH || process.env.DB_HOST, port: 5432,
    database: process.env.DB_DATABASE_RRHH || 'rrhh_db',
    user: process.env.DB_USERNAME_RRHH || process.env.DB_USERNAME,
    password: process.env.DB_PASSWORD_RRHH || process.env.DB_PASSWORD,
    ssl: { rejectUnauthorized: false }
  });
  await pgR.connect();
  const r2 = await pgR.query(
    `SELECT pl.empleado_id, e.codigo, pl.dias_asueto, pl.horas_nocturnas, pl.salario_neto
     FROM planilla_lineas pl
     JOIN empleados e ON e.id = pl.empleado_id
     WHERE pl.planilla_id = 11 AND e.codigo IN ('2556','2557','2558') AND pl.estado = 'activo'`
  );
  console.log('RRHH DB planilla:', r2.rows);

  await pg.end();
  await pgR.end();
}
main().catch(e => console.error(e.message));
