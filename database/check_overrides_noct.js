require('dotenv').config({ path: require('path').join(__dirname, '..', '.env') });
const { Client } = require('pg');
const pg = new Client({
  host: process.env.DB_HOST, port: 5432, database: 'rrhh_db',
  user: process.env.DB_USERNAME, password: process.env.DB_PASSWORD, ssl: { rejectUnauthorized: false }
});
pg.connect().then(async () => {
  const r = await pg.query(`
    SELECT pl.empleado_id, e.codigo,
           pl.horas_extras, pl.horas_extras_override,
           pl.horas_nocturnas, pl.horas_nocturnas_override
    FROM planilla_lineas pl
    JOIN empleados e ON e.id = pl.empleado_id
    WHERE pl.planilla_id=11 AND pl.estado='activo'
      AND (pl.horas_nocturnas > 0 OR pl.horas_extras > 0)
    ORDER BY e.codigo
  `);
  console.log('Empleados con HE o noct no-cero:');
  for (const row of r.rows) {
    const heOv  = row.horas_extras_override !== null ? `✓(${row.horas_extras_override})` : '✗';
    const nOv   = row.horas_nocturnas_override !== null ? `✓(${row.horas_nocturnas_override})` : '✗';
    console.log(`  ${row.codigo.padStart(4)}  HE=${parseFloat(row.horas_extras||0)}h  HE_OV=${heOv}  Noct=${parseFloat(row.horas_nocturnas||0)}h  Noct_OV=${nOv}`);
  }
  const sinNoctOv = r.rows.filter(x => parseFloat(x.horas_nocturnas||0) > 0 && x.horas_nocturnas_override === null);
  const sinHeOv   = r.rows.filter(x => parseFloat(x.horas_extras||0) > 0 && x.horas_extras_override === null);
  console.log(`\nSin Noct_OV (se perderían en recalculate): ${sinNoctOv.length}`);
  console.log(`Sin HE_OV   (se perderían en recalculate): ${sinHeOv.length}`);
  await pg.end();
}).catch(e => console.error(e.message));
