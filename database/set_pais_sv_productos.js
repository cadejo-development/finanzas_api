/**
 * set_pais_sv_productos.js
 * Actualiza todos los productos sin pais asignado a 'SV'.
 * Se ejecuta una sola vez para migrar datos existentes.
 */
require('dotenv').config();
const { Client } = require('pg');

async function run() {
  const pg = new Client({
    host:     process.env.DB_HOST_COMPRAS,
    port:     parseInt(process.env.DB_PORT_COMPRAS ?? '5432'),
    database: process.env.DB_DATABASE_COMPRAS,
    user:     process.env.DB_USERNAME_COMPRAS ?? process.env.DB_USERNAME,
    password: process.env.DB_PASSWORD_COMPRAS ?? process.env.DB_PASSWORD,
    ssl:      { rejectUnauthorized: false },
  });

  await pg.connect();

  const count = await pg.query("SELECT COUNT(*) FROM productos WHERE pais IS NULL");
  console.log(`Productos sin pais: ${count.rows[0].count}`);

  const result = await pg.query("UPDATE productos SET pais = 'SV' WHERE pais IS NULL");
  console.log(`Actualizados: ${result.rowCount} productos → pais = 'SV'`);

  await pg.end();
}

run().catch(e => { console.error(e.message); process.exit(1); });
