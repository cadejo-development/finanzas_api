/**
 * check_2337.js — revisar empleado 2337 Williams Pineda Melendez
 * RRHH.liquido=0 en Excel pero SIS tiene fer=1 y liquido=12.23
 */
require('dotenv').config({ path: require('path').join(__dirname, '..', '.env') });
const XLSX = require('xlsx');
const { Client } = require('pg');

const RRHH_FILE = 'C:\\Users\\administrator\\Downloads\\PLANILLA DE SALARIOS 2QNOVIEMBRE2026.xlsx';

async function main() {
  // Leer RRHH Excel para 2337
  const wb = XLSX.readFile(RRHH_FILE, { raw: true });
  const ws = wb.Sheets['Sheet1'] || wb.Sheets[wb.SheetNames[0]];
  const raw = XLSX.utils.sheet_to_json(ws, { header: 1, defval: null, raw: true });

  let found = null;
  for (let i = 1; i < raw.length; i++) {
    const row = raw[i];
    const cod = row[0] ? String(row[0]).trim() : null;
    if (cod === '2337') { found = row; break; }
  }

  if (found) {
    console.log('RRHH Excel row 2337:');
    found.forEach((v, j) => { if (v !== null && v !== undefined && v !== '') console.log(`  col ${j}: ${v}`); });
  } else {
    console.log('2337 NO encontrado en Excel RRHH');
  }

  // Verificar en DB
  const pgR = new Client({
    host: process.env.DB_HOST_RRHH || process.env.DB_HOST, port: 5432,
    database: process.env.DB_DATABASE_RRHH || 'rrhh_db',
    user: process.env.DB_USERNAME_RRHH || process.env.DB_USERNAME,
    password: process.env.DB_PASSWORD_RRHH || process.env.DB_PASSWORD,
    ssl: { rejectUnauthorized: false }
  });
  await pgR.connect();

  const pgC = new Client({
    host: process.env.DB_HOST, port: 5432,
    database: process.env.DB_DATABASE, user: process.env.DB_USERNAME,
    password: process.env.DB_PASSWORD, ssl: { rejectUnauthorized: false }
  });
  await pgC.connect();

  const empR = await pgC.query(`SELECT id, codigo FROM empleados WHERE codigo='2337'`);
  console.log('\nCore DB empleado 2337:', empR.rows);

  if (empR.rows.length > 0) {
    const eid = empR.rows[0].id;
    const linR = await pgR.query(
      `SELECT * FROM planilla_lineas WHERE planilla_id=11 AND empleado_id=$1 AND estado='activo'`,
      [eid]
    );
    console.log('Planilla linea 2337:', JSON.stringify(linR.rows[0], null, 2));
  }

  await pgR.end();
  await pgC.end();
}
main().catch(e => console.error(e.message));
