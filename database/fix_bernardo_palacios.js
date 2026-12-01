/**
 * fix_bernardo_palacios.js
 *
 * 1. Bernardo Sequeira (cod 1003): suspende su ODD de Ahorro Mantenimiento
 * 2. Palacios (cod 1773, emp_id=55):
 *    - Elimina registro IPSFA de expediente_documentos
 *    - Inserta marcador SIN_PENSION (no descuenta AFP ni IPSFA, solo ISSS)
 */
require('dotenv').config({ path: require('path').join(__dirname, '..', '.env') });
const { Pool } = require('pg');

const pgCore = new Pool({
  host:     process.env.DB_HOST,
  port:     parseInt(process.env.DB_PORT || 5432),
  database: process.env.DB_DATABASE,
  user:     process.env.DB_USERNAME,
  password: process.env.DB_PASSWORD,
  ssl:      { rejectUnauthorized: false },
});

const pgRrhh = new Pool({
  host:     process.env.DB_HOST_RRHH     || process.env.DB_HOST,
  port:     parseInt(process.env.DB_PORT_RRHH || process.env.DB_PORT || 5432),
  database: process.env.DB_DATABASE_RRHH || 'rrhh_db',
  user:     process.env.DB_USERNAME_RRHH || process.env.DB_USERNAME,
  password: process.env.DB_PASSWORD_RRHH || process.env.DB_PASSWORD,
  ssl:      { rejectUnauthorized: false },
});

const NOW = new Date();

async function run() {
  // ── 1. Bernardo Sequeira (cod 1003) — Suspender ODD Ahorro Mantenimiento ─────
  console.log('\n=== 1. Bernardo Sequeira (cod 1003) — Suspender ODD Ahorro Mantenimiento ===');

  const { rows: [bernardo] } = await pgCore.query(
    `SELECT id, nombres, apellidos FROM empleados WHERE codigo = '1003' LIMIT 1`
  );
  if (!bernardo) {
    console.log('  ERROR: empleado 1003 no encontrado en core_db');
  } else {
    console.log(`  emp_id=${bernardo.id}  ${bernardo.nombres} ${bernardo.apellidos}`);

    const { rows: odds } = await pgCore.query(`
      SELECT od.id, a.nombre AS acreedor, od.monto_q1, od.monto_q2, es.nombre AS estado
      FROM ordenes_descuento od
      JOIN acreedores a ON a.id = od.acreedor_id
      JOIN estados_orden_descuento es ON es.id = od.estado_id
      WHERE od.empleado_id = $1
      ORDER BY od.id
    `, [bernardo.id]);

    console.log('  ODD actuales:');
    odds.forEach(o => console.log(`    ODD#${o.id}  ${o.acreedor}  q1=$${o.monto_q1}  [${o.estado}]`));

    // Buscar por nombre (Ahorro / Mantenimiento) o por monto $1261.10
    const oddTarget = odds.find(o =>
      o.acreedor.toUpperCase().includes('AHORRO') ||
      o.acreedor.toUpperCase().includes('MANTEN') ||
      Math.abs(parseFloat(o.monto_q1) - 1261.10) < 0.01
    );

    if (!oddTarget) {
      console.log('  WARN: no se encontró ODD de Ahorro Mantenimiento — revisar manualmente');
    } else if (oddTarget.estado === 'Suspendida') {
      console.log(`  ODD#${oddTarget.id} "${oddTarget.acreedor}" ya está Suspendida`);
    } else {
      await pgCore.query(
        `UPDATE ordenes_descuento SET estado_id = 2, updated_at = $1 WHERE id = $2`,
        [NOW, oddTarget.id]
      );
      console.log(`  ODD#${oddTarget.id} "${oddTarget.acreedor}" $${oddTarget.monto_q1} → Suspendida OK`);
    }
  }

  // ── 2. Palacios (cod 1773, emp_id=55) — Sin AFP ni IPSFA, solo ISSS ──────────
  console.log('\n=== 2. Palacios (cod 1773, emp_id=55) — Sin AFP ni IPSFA ===');

  // Eliminar registro IPSFA existente
  const { rowCount: deleted } = await pgRrhh.query(`
    DELETE FROM expediente_documentos
    WHERE empleado_id = 55
      AND tipo = 'afp'
      AND UPPER(entidad_emisora) LIKE '%IPSFA%'
  `);
  console.log(`  Registros IPSFA eliminados: ${deleted}`);

  // Eliminar cualquier otro registro AFP que pudiera existir para limpieza
  const { rows: otrosAfp } = await pgRrhh.query(`
    SELECT id, entidad_emisora FROM expediente_documentos
    WHERE empleado_id = 55 AND tipo = 'afp'
  `);
  if (otrosAfp.length > 0) {
    console.log('  Otros registros AFP encontrados:', otrosAfp.map(r => `id=${r.id} "${r.entidad_emisora}"`).join(', '));
  }

  // Verificar si ya existe marcador SIN_PENSION
  const { rows: yaExiste } = await pgRrhh.query(`
    SELECT id FROM expediente_documentos
    WHERE empleado_id = 55 AND tipo = 'afp' AND entidad_emisora = 'SIN_PENSION'
  `);

  if (yaExiste.length > 0) {
    console.log(`  Marcador SIN_PENSION ya existe: id=${yaExiste[0].id}`);
  } else {
    const { rows: [ins] } = await pgRrhh.query(`
      INSERT INTO expediente_documentos (empleado_id, tipo, entidad_emisora, created_at, updated_at)
      VALUES (55, 'afp', 'SIN_PENSION', $1, $1)
      RETURNING id
    `, [NOW]);
    console.log(`  Marcador SIN_PENSION insertado: id=${ins.id}`);
  }

  // Verificar estado final
  const { rows: docs } = await pgRrhh.query(`
    SELECT id, tipo, entidad_emisora FROM expediente_documentos
    WHERE empleado_id = 55 AND tipo = 'afp'
    ORDER BY id
  `);
  console.log('  Estado final expediente_documentos emp_id=55:');
  docs.forEach(d => console.log(`    id=${d.id}  tipo=${d.tipo}  entidad_emisora=${d.entidad_emisora}`));

  await pgCore.end();
  await pgRrhh.end();
  console.log('\nListo.');
}

run().catch(e => { console.error('ERROR:', e.message); process.exit(1); });
