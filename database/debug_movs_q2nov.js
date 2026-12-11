require('dotenv').config({ path: require('path').join(__dirname, '..', '.env') });
const { Client } = require('pg');
const pg = new Client({
  host: process.env.DB_HOST, port: 5432, database: 'rrhh_db',
  user: process.env.DB_USERNAME, password: process.env.DB_PASSWORD, ssl: { rejectUnauthorized: false }
});
pg.connect().then(async () => {
  const r1 = await pg.query(`
    SELECT pm.empleado_id, e.codigo, pm.tipo, pm.dias, pm.monto, pm.estado
    FROM planilla_movimientos pm JOIN empleados e ON e.id=pm.empleado_id
    WHERE pm.planilla_id=11 AND pm.tipo='horas_extras' AND pm.estado='activo'
    ORDER BY e.codigo
  `);
  console.log('Movs HE activos:');
  for (const row of r1.rows)
    console.log(`  ${row.codigo}  dias=${row.dias}  monto=${row.monto}`);

  const r2 = await pg.query(`
    SELECT pm.empleado_id, e.codigo, pm.tipo, pm.dias, pm.monto, pm.estado
    FROM planilla_movimientos pm JOIN empleados e ON e.id=pm.empleado_id
    WHERE pm.planilla_id=11 AND pm.tipo='nocturnidad'
      AND e.codigo IN ('2490','2367','2392','1567','1765')
    ORDER BY e.codigo, pm.estado
  `);
  console.log('\nMovs noct de 2490/2367/2392/1567/1765:');
  for (const row of r2.rows)
    console.log(`  ${row.codigo}  estado=${row.estado}  dias=${row.dias}  monto=${row.monto}`);

  // Ver líneas actuales de esos empleados
  const r3 = await pg.query(`
    SELECT e.codigo, pl.horas_nocturnas, pl.monto_nocturnidades, pl.horas_nocturnas_override
    FROM planilla_lineas pl JOIN empleados e ON e.id=pl.empleado_id
    WHERE pl.planilla_id=11 AND pl.estado='activo'
      AND e.codigo IN ('2490','2367','2392','1567','1765')
    ORDER BY e.codigo
  `);
  console.log('\nLineas noct de 2490/2367/2392/1567/1765:');
  for (const row of r3.rows)
    console.log(`  ${row.codigo}  noct=${row.horas_nocturnas}h  monto=${row.monto_nocturnidades}  override=${row.horas_nocturnas_override}`);

  await pg.end();
}).catch(e => console.error(e.message));
