/**
 * Anula el movimiento de asueto id=56918 de empleado 2337 en planilla 11.
 * RRHH no quiere pagar ese asueto (el empleado tiene incapacidad todo el período).
 */
require('dotenv').config({ path: require('path').join(__dirname, '..', '.env') });
const { Client } = require('pg');
const pg = new Client({ host: process.env.DB_HOST, port:5432, database:'rrhh_db', user:process.env.DB_USERNAME, password:process.env.DB_PASSWORD, ssl:{rejectUnauthorized:false} });
pg.connect().then(async () => {
  const apply = process.argv.includes('--apply');

  const r = await pg.query(
    `SELECT pm.id, e.codigo, pm.tipo, pm.monto, pm.dias, pm.concepto, pm.estado
     FROM planilla_movimientos pm JOIN empleados e ON e.id=pm.empleado_id
     WHERE pm.id = 56918`
  );
  if (r.rows.length === 0) { console.log('Movimiento 56918 no encontrado'); await pg.end(); return; }
  const mov = r.rows[0];
  console.log('Movimiento a anular:', JSON.stringify(mov));

  if (!apply) {
    console.log('\n⚠️  Modo lectura. Pasa --apply para anular.');
    await pg.end(); return;
  }

  await pg.query(
    `UPDATE planilla_movimientos SET estado='anulado', updated_at=now() WHERE id=56918`
  );
  console.log('✓ Movimiento 56918 anulado.');
  await pg.end();
}).catch(e => console.error(e.message));
