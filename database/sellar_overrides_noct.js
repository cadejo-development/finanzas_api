/**
 * sellar_overrides_noct.js
 * Para empleados con horas_nocturnas > 0 pero sin horas_nocturnas_override,
 * sella el valor actual como override e inserta el movimiento correspondiente.
 * Esto hace que el próximo recalculate respete los valores ya cuadrados.
 *
 * También sella horas_extras_override para el único caso sin override (2234).
 *
 * Uso:
 *   node database/sellar_overrides_noct.js         → dry-run
 *   node database/sellar_overrides_noct.js --apply → aplica
 */
require('dotenv').config({ path: require('path').join(__dirname, '..', '.env') });
const { Client } = require('pg');

const PLANILLA_ID = 11;

const cfgRrhh = {
  host: process.env.DB_HOST_RRHH || process.env.DB_HOST, port: 5432,
  database: process.env.DB_DATABASE_RRHH || 'rrhh_db',
  user: process.env.DB_USERNAME_RRHH || process.env.DB_USERNAME,
  password: process.env.DB_PASSWORD_RRHH || process.env.DB_PASSWORD,
  ssl: { rejectUnauthorized: false },
};

async function main() {
  const apply = process.argv.includes('--apply');
  const pg = new Client(cfgRrhh);
  await pg.connect();

  // Empleados con noct no-cero pero sin override
  const noctR = await pg.query(`
    SELECT pl.empleado_id, e.codigo,
           pl.horas_nocturnas, pl.monto_nocturnidades
    FROM planilla_lineas pl
    JOIN empleados e ON e.id = pl.empleado_id
    WHERE pl.planilla_id=$1 AND pl.estado='activo'
      AND pl.horas_nocturnas > 0
      AND pl.horas_nocturnas_override IS NULL
    ORDER BY e.codigo
  `, [PLANILLA_ID]);

  // Empleados con HE no-cero pero sin override
  const heR = await pg.query(`
    SELECT pl.empleado_id, e.codigo,
           pl.horas_extras, pl.monto_horas_extras
    FROM planilla_lineas pl
    JOIN empleados e ON e.id = pl.empleado_id
    WHERE pl.planilla_id=$1 AND pl.estado='activo'
      AND pl.horas_extras > 0
      AND pl.horas_extras_override IS NULL
    ORDER BY e.codigo
  `, [PLANILLA_ID]);

  console.log(`\n=== SELLAR OVERRIDES NOCT/HE — planilla_id=${PLANILLA_ID} ===`);
  console.log(`Modo: ${apply ? '⚡ APLICANDO' : '👁 SOLO LECTURA'}\n`);

  console.log(`Noct sin override: ${noctR.rows.length}`);
  console.log(`HE   sin override: ${heR.rows.length}\n`);

  for (const r of noctR.rows) {
    const h = parseFloat(r.horas_nocturnas);
    const m = parseFloat(r.monto_nocturnidades);
    console.log(`  ${r.codigo.padStart(4)}  noct=${h}h ($${m.toFixed(2)})  → override=${h}`);

    if (apply) {
      // Anular movimientos de nocturnidad activos existentes
      await pg.query(
        `UPDATE planilla_movimientos SET estado='anulado', updated_at=now()
         WHERE planilla_id=$1 AND empleado_id=$2 AND tipo='nocturnidad' AND estado='activo'`,
        [PLANILLA_ID, r.empleado_id]
      );
      // Insertar movimiento nuevo con el valor actual
      await pg.query(
        `INSERT INTO planilla_movimientos
           (planilla_id, empleado_id, tipo, concepto, dias, monto, estado, created_at, updated_at)
         VALUES ($1, $2, 'nocturnidad', $3, $4, $5, 'activo', now(), now())`,
        [PLANILLA_ID, r.empleado_id, `Recargo nocturno (${h}h)`, h, m]
      );
      // Guardar override en la línea
      await pg.query(
        `UPDATE planilla_lineas SET horas_nocturnas_override=$1, updated_at=now()
         WHERE planilla_id=$2 AND empleado_id=$3 AND estado='activo'`,
        [h, PLANILLA_ID, r.empleado_id]
      );
    }
  }

  for (const r of heR.rows) {
    const h = parseFloat(r.horas_extras);
    const m = parseFloat(r.monto_horas_extras);
    console.log(`  ${r.codigo.padStart(4)}  HE=${h}h ($${m.toFixed(2)})  → override=${h}`);

    if (apply) {
      await pg.query(
        `UPDATE planilla_movimientos SET estado='anulado', updated_at=now()
         WHERE planilla_id=$1 AND empleado_id=$2 AND tipo='horas_extras' AND estado='activo'`,
        [PLANILLA_ID, r.empleado_id]
      );
      await pg.query(
        `INSERT INTO planilla_movimientos
           (planilla_id, empleado_id, tipo, concepto, dias, monto, estado, created_at, updated_at)
         VALUES ($1, $2, 'horas_extras', $3, $4, $5, 'activo', now(), now())`,
        [PLANILLA_ID, r.empleado_id, `Horas extras aprobadas (${h}h)`, h, m]
      );
      await pg.query(
        `UPDATE planilla_lineas SET horas_extras_override=$1, updated_at=now()
         WHERE planilla_id=$2 AND empleado_id=$3 AND estado='activo'`,
        [h, PLANILLA_ID, r.empleado_id]
      );
    }
  }

  console.log(`\n${'═'.repeat(55)}`);
  if (!apply) {
    console.log(`⚠️  ${noctR.rows.length + heR.rows.length} empleados sin override.`);
    console.log(`    Pasa --apply para sellar.`);
  } else {
    console.log(`✅ ${noctR.rows.length} noct + ${heR.rows.length} HE sellados.`);
    console.log(`   ✅ Ahora puedes recalcular — todos los valores sobrevivirán.`);
  }

  await pg.end();
}
main().catch(e => { console.error('ERROR:', e.message); process.exit(1); });
