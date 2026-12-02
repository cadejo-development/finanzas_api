const { Client } = require('pg');
require('dotenv').config({ path: __dirname + '/../.env' });

const SSL = { rejectUnauthorized: false };
const CFG = {
  host: process.env.DB_HOST,
  port: parseInt(process.env.DB_PORT || '5432'),
  database: process.env.DB_DATABASE,
  user: process.env.DB_USERNAME,
  password: process.env.DB_PASSWORD,
  ssl: SSL,
};

async function main() {
  const db = new Client(CFG);
  await db.connect();
  console.log('Conectado a core_db OK');

  // Daniela id=1440 cod=2731 → despedida 2026-11-23
  // Bryan   id=1443 cod=2734 → renuncia  2026-11-22
  const inserts = [
    { empleado_id: 1440, tipo_planilla_id: 2, fecha_inicio: '2026-11-01', fecha_fin: '2026-11-23' },
    { empleado_id: 1443, tipo_planilla_id: 2, fecha_inicio: '2026-11-01', fecha_fin: '2026-11-22' },
  ];

  for (const r of inserts) {
    // Verificar que no exista ya
    const exists = await db.query(
      `SELECT id FROM empleado_tipo_planilla WHERE empleado_id=$1 AND tipo_planilla_id=$2`,
      [r.empleado_id, r.tipo_planilla_id]
    );
    if (exists.rows.length > 0) {
      console.log(`empleado_id=${r.empleado_id}: ya tiene honorarios (id=${exists.rows[0].id})`);
      continue;
    }
    const ins = await db.query(
      `INSERT INTO empleado_tipo_planilla (empleado_id, tipo_planilla_id, fecha_inicio, fecha_fin, created_at, updated_at)
       VALUES ($1, $2, $3, $4, NOW(), NOW()) RETURNING id`,
      [r.empleado_id, r.tipo_planilla_id, r.fecha_inicio, r.fecha_fin]
    );
    console.log(`empleado_id=${r.empleado_id}: insertado id=${ins.rows[0].id} → honorarios ${r.fecha_inicio} → ${r.fecha_fin}`);
  }

  await db.end();
  console.log('✓ Listo.');
}
main().catch(e => { console.error('ERROR:', e.message); process.exit(1); });
