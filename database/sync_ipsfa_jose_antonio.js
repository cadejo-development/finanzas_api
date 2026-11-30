/**
 * Trae el instituto previsional de Jose Antonio Martinez Peña (código 1020)
 * desde Brilo (SQL Server, solo lectura) y crea/actualiza el expediente_documentos
 * con tipo='afp', entidad_emisora='IPSFA' en RDS (PostgreSQL).
 *
 * Ejecutar una sola vez:
 *   node database/sync_ipsfa_jose_antonio.js
 */
require('dotenv').config({ path: require('path').join(__dirname, '..', '.env') });

const sql  = require('mssql');
const { Pool } = require('pg');

// ── Brilo (SQL Server, solo lectura) ─────────────────────────────────────────
const sqlConfig = {
  server:   process.env.DB_HOST_ORIGEN,
  port:     parseInt(process.env.DB_PORT_ORIGEN),
  database: process.env.DB_DATABASE_ORIGEN || 'olInventario',
  user:     process.env.DB_USERNAME_ORIGEN,
  password: process.env.DB_PASSWORD_ORIGEN,
  options:  { encrypt: false, trustServerCertificate: true },
  requestTimeout: 60000,
};

// ── RDS PostgreSQL — core_db (pgsql) para buscar el empleado ─────────────────
const pgCore = new Pool({
  host:     process.env.DB_HOST     || process.env.DB_HOST_PGSQL,
  port:     parseInt(process.env.DB_PORT || 5432),
  database: process.env.DB_DATABASE || process.env.DB_DATABASE_PGSQL || 'core_db',
  user:     process.env.DB_USERNAME || process.env.DB_USERNAME_PGSQL,
  password: process.env.DB_PASSWORD || process.env.DB_PASSWORD_PGSQL,
  ssl:      { rejectUnauthorized: false },
});

// ── RDS PostgreSQL — rrhh_db para expediente_documentos ──────────────────────
const pgRrhh = new Pool({
  host:     process.env.DB_HOST_RRHH     || process.env.DB_HOST,
  port:     parseInt(process.env.DB_PORT_RRHH || process.env.DB_PORT || 5432),
  database: process.env.DB_DATABASE_RRHH || 'rrhh_db',
  user:     process.env.DB_USERNAME_RRHH || process.env.DB_USERNAME,
  password: process.env.DB_PASSWORD_RRHH || process.env.DB_PASSWORD,
  ssl:      { rejectUnauthorized: false },
});

const CODIGO = '1020';

async function run() {
  // 1. Consultar Brilo — solo lectura
  const pool = await sql.connect(sqlConfig);

  // Empleado con su iprId
  const empRes = await pool.request().query(`
    SELECT e.empCodigo, e.empNombres, e.empApellidos, e.iprId,
           i.iprNombreAbr, i.iprCodigo, i.iprRazonSocial
    FROM olComun.dbo.Empleados e
    LEFT JOIN olComun.dbo.InstPrevisional i ON i.iprId = e.iprId
    WHERE e.empCodigo = '${CODIGO}'
  `);

  if (!empRes.recordset.length) {
    console.error('Empleado código', CODIGO, 'no encontrado en Brilo.');
    await pool.close(); await pg.end(); return;
  }

  const emp = empRes.recordset[0];
  console.log('Brilo — empleado:');
  console.log(`  Nombre: ${emp.empNombres} ${emp.empApellidos}`);
  console.log(`  iprId:  ${emp.iprId}`);
  console.log(`  Institución previsional: ${emp.iprRazonSocial} (${emp.iprNombreAbr} / ${emp.iprCodigo})`);

  await pool.close();

  const iprNombre = (emp.iprNombreAbr || '').toUpperCase();
  const iprCodigo = (emp.iprCodigo    || '').toUpperCase();
  const esIpsfa   = iprNombre.includes('IPSFA') || iprCodigo.includes('IPSFA');

  if (!esIpsfa) {
    console.log('\nLa institución previsional en Brilo NO es IPSFA:', emp.iprNombreAbr);
    console.log('No se realiza cambio.');
    await pg.end(); return;
  }

  console.log('\nConfirmado: institución previsional es IPSFA.');

  // 2. Buscar el empleado en RDS (core_db)
  const empRds = await pgCore.query(
    `SELECT id, nombres, apellidos FROM empleados WHERE codigo = $1 LIMIT 1`,
    [CODIGO]
  );

  if (!empRds.rows.length) {
    console.error('Empleado con código', CODIGO, 'no encontrado en core_db.');
    await pgCore.end(); await pgRrhh.end(); return;
  }

  const { id: empleadoId, nombres, apellidos } = empRds.rows[0];
  console.log(`\nEmpleado en RDS: ${nombres} ${apellidos} (id=${empleadoId})`);

  // 3. Verificar si ya existe documento AFP/IPSFA en rrhh_db
  const docExistente = await pgRrhh.query(
    `SELECT id, entidad_emisora FROM expediente_documentos
     WHERE empleado_id = $1 AND tipo = 'afp'
     ORDER BY created_at DESC LIMIT 1`,
    [empleadoId]
  );

  if (docExistente.rows.length > 0) {
    const doc = docExistente.rows[0];
    console.log(`\nYa existe documento AFP (id=${doc.id}): entidad_emisora="${doc.entidad_emisora}"`);

    if (String(doc.entidad_emisora).toUpperCase().includes('IPSFA')) {
      console.log('El documento ya tiene IPSFA. No se requiere acción.');
    } else {
      console.log(`Actualizando entidad_emisora de "${doc.entidad_emisora}" → "IPSFA"...`);
      await pgRrhh.query(
        `UPDATE expediente_documentos SET entidad_emisora = $1, updated_at = NOW()
         WHERE id = $2`,
        ['IPSFA', doc.id]
      );
      console.log('Actualizado correctamente.');
    }
  } else {
    console.log('\nNo existe documento AFP para este empleado. Creando registro IPSFA...');
    const insert = await pgRrhh.query(
      `INSERT INTO expediente_documentos
         (empleado_id, tipo, entidad_emisora, created_at, updated_at)
       VALUES ($1, 'afp', 'IPSFA', NOW(), NOW())
       RETURNING id`,
      [empleadoId]
    );
    console.log(`Documento IPSFA creado con id=${insert.rows[0].id}`);
  }

  await pgCore.end();
  await pgRrhh.end();
  console.log('\nListo.');
}

run().catch(e => {
  console.error('Error:', e.message);
  process.exit(1);
});
