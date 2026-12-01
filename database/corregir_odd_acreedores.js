/**
 * corregir_odd_acreedores.js
 * - ODD#24 Sonia Margarita (1666): HABITAT → Banco Agrícola
 * - ODD#47 Daniel González (2454): Fiado App → Banco Davivienda
 * - Crea ODD PGR $80 para Orellana (1083, emp_id=12)
 * Detectado en comparativo Excel RRHH vs sistema Nov 2026 Q1
 */
require('dotenv').config({ path: require('path').join(__dirname, '..', '.env') });
const { Pool } = require('pg');

const pg = new Pool({
  host: process.env.DB_HOST, port: Number(process.env.DB_PORT) || 5432,
  database: process.env.DB_DATABASE, user: process.env.DB_USERNAME,
  password: process.env.DB_PASSWORD, ssl: { rejectUnauthorized: false },
});

const NOW = new Date();

async function run() {
  // ODD#24 Sonia: HABITAT (id=17) → Banco Agrícola (id=1)
  await pg.query('UPDATE ordenes_descuento SET acreedor_id=1, updated_at=$1 WHERE id=24', [NOW]);
  console.log('ODD#24 Sonia Margarita (1666): HABITAT → Banco Agrícola OK');

  // ODD#47 Daniel: Fiado App (id=19) → Banco Davivienda (id=2)
  await pg.query('UPDATE ordenes_descuento SET acreedor_id=2, updated_at=$1 WHERE id=47', [NOW]);
  console.log('ODD#47 Daniel González (2454): Fiado App → Banco Davivienda OK');

  // Crear ODD PGR $80 para Orellana (emp_id=12) — Procuraduria no estaba en lista original
  const { rows: [ins] } = await pg.query(`
    INSERT INTO ordenes_descuento
      (empleado_id, acreedor_id, estado_id, monto_q1, monto_q2, referencia, fecha_inicio, fecha_fin, notas, aud_usuario, created_at, updated_at)
    VALUES (12, 7, 1, 80.00, 80.00, null, '2026-11-01', null, 'Creada desde comparativo Excel RRHH Nov 2026 Q1', 'sistema', $1, $1)
    RETURNING id
  `, [NOW]);
  console.log(`ODD PGR Orellana (1083) creada: id=${ins.id}`);

  await pg.end();
  console.log('Listo.');
}

run().catch(e => { console.error('ERROR:', e.message); process.exit(1); });
