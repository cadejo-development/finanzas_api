/**
 * check_odd_brilo.js
 * Verifica en Brilo (SQL Server):
 *  1. AFP/IPSFA de Jose Adán Palacios (cod 1773) y Jose Antonio Martinez (cod 1020)
 *  2. Préstamos/descuentos fijos de los empleados con ODD faltantes en nuestro sistema
 */
require('dotenv').config({ path: require('path').join(__dirname, '..', '.env') });
const sql = require('mssql');

const MSSQL_CFG = {
  user:     process.env.DB_USERNAME_ORIGEN,
  password: process.env.DB_PASSWORD_ORIGEN,
  server:   process.env.DB_HOST_ORIGEN,
  port:     Number(process.env.DB_PORT_ORIGEN) || 2033,
  database: process.env.DB_DATABASE_ORIGEN,
  options: { trustServerCertificate: true, encrypt: false, connectTimeout: 15000 },
  requestTimeout: 60000,
};

// Códigos de empleados a verificar
const CODIGOS_ODD   = ['1027', '1810', '2181', '2253', '2556', '2563', '2597', '2631'];
const CODIGOS_IPSFA = ['1773', '1020'];
const TODOS_CODIGOS = [...new Set([...CODIGOS_ODD, ...CODIGOS_IPSFA])];

function sep(title) { console.log(`\n${'═'.repeat(60)}\n  ${title}\n${'═'.repeat(60)}`); }

async function run() {
  const pool = await sql.connect(MSSQL_CFG);
  console.log('Conectado a Brilo OK\n');

  // ── 1. AFP/IPSFA de los empleados relevantes ────────────────────────────────
  sep('1. AFP / IPSFA por empleado');
  const afpRes = await pool.request().query(`
    SELECT
      e.empCodigo,
      e.empNombres + ' ' + e.empApellidos AS nombre,
      e.empNumIPR,
      e.iprId,
      ipr.iprNombreAbr,
      e.empActivo
    FROM olComun.dbo.Empleados e WITH (NOLOCK)
    LEFT JOIN olComun.dbo.InstPrevisional ipr WITH (NOLOCK) ON ipr.iprId = e.iprId
    WHERE e.empCodigo IN (${TODOS_CODIGOS.map(c => `'${c}'`).join(',')})
    ORDER BY e.empCodigo
  `);
  console.log('Cod    | Nombre                          | iprId | IPR         | Activo');
  console.log('-------|----------------------------------|-------|-------------|-------');
  for (const r of afpRes.recordset) {
    const marker = CODIGOS_IPSFA.includes(String(r.empCodigo)) ? ' <-- IPSFA CHECK' : '';
    console.log(
      String(r.empCodigo).padEnd(6) + ' | ' +
      (r.nombre || '').substring(0,33).padEnd(33) + '| ' +
      String(r.iprId || '').padEnd(5) + ' | ' +
      (r.iprNombreAbr || '').padEnd(11) + ' | ' +
      r.empActivo + marker
    );
  }

  // ── 2. Explorar tablas de préstamos/descuentos disponibles ──────────────────
  sep('2. Tablas de préstamos/descuentos en Brilo');
  const tablesRes = await pool.request().query(`
    SELECT TABLE_NAME
    FROM INFORMATION_SCHEMA.TABLES
    WHERE TABLE_CATALOG = DB_NAME()
      AND TABLE_TYPE = 'BASE TABLE'
      AND (
        TABLE_NAME LIKE '%restamo%'
        OR TABLE_NAME LIKE '%Credito%'
        OR TABLE_NAME LIKE '%Descuento%'
        OR TABLE_NAME LIKE '%Deduccion%'
        OR TABLE_NAME LIKE '%Deducc%'
        OR TABLE_NAME LIKE '%Retencion%'
      )
    ORDER BY TABLE_NAME
  `);
  if (tablesRes.recordset.length === 0) {
    console.log('No se encontraron tablas de préstamos/descuentos con esos patrones.');
  } else {
    tablesRes.recordset.forEach(r => console.log(' -', r.TABLE_NAME));
  }

  // ── 3. Intentar consultar tablas comunes de descuentos ──────────────────────
  sep('3. Descuentos/retenciones de los empleados ODD');

  // Intentar EmpDescuentos o similar
  const descTablesToTry = [
    { table: 'olComun.dbo.EmpDescuentos', empCol: 'empCodigo' },
    { table: 'olComun.dbo.Descuentos',    empCol: 'empCodigo' },
    { table: 'olComun.dbo.Prestamos',     empCol: 'empCodigo' },
    { table: 'olComun.dbo.EmpPrestamos',  empCol: 'empCodigo' },
  ];
  for (const { table, empCol } of descTablesToTry) {
    try {
      const r = await pool.request().query(`SELECT TOP 1 * FROM ${table}`);
      const cols = Object.keys(r.recordset[0] || {}).join(', ');
      console.log(`\nTabla ${table} — columnas: ${cols}`);
      // Buscar registros para nuestros empleados
      const r2 = await pool.request().query(`
        SELECT * FROM ${table}
        WHERE ${empCol} IN (${CODIGOS_ODD.map(c => `'${c}'`).join(',')})
      `);
      console.log(`  Registros encontrados: ${r2.recordset.length}`);
      r2.recordset.forEach(row => console.log('   ', JSON.stringify(row)));
    } catch(e) {
      console.log(`Tabla ${table}: no existe o error (${e.message.substring(0,60)})`);
    }
  }

  // ── 4. Buscar por empId en tablas de préstamos  ─────────────────────────────
  sep('4. empId de los empleados ODD para buscar en otras tablas');
  const empIdsRes = await pool.request().query(`
    SELECT e.empId, e.empCodigo, e.empNombres + ' ' + e.empApellidos AS nombre
    FROM olComun.dbo.Empleados e WITH (NOLOCK)
    WHERE e.empCodigo IN (${CODIGOS_ODD.map(c => `'${c}'`).join(',')})
    ORDER BY e.empCodigo
  `);
  empIdsRes.recordset.forEach(r =>
    console.log(`  empCodigo=${r.empCodigo}  empId=${r.empId}  ${r.nombre}`)
  );

  const empIds = empIdsRes.recordset.map(r => r.empId).filter(Boolean);
  if (empIds.length > 0) {
    // Buscar tablas que usen empId
    const descTablesEmpId = [
      'olComun.dbo.EmpDescuentos',
      'olComun.dbo.Prestamos',
      'olComun.dbo.EmpPrestamos',
      'olComun.dbo.Deducciones',
      'olComun.dbo.EmpDeducciones',
    ];
    for (const table of descTablesEmpId) {
      try {
        const r = await pool.request().query(`
          SELECT TOP 1 * FROM ${table} WHERE empId IN (${empIds.join(',')})
        `);
        if (r.recordset.length > 0) {
          console.log(`\nEncontrado en ${table}:`);
          r.recordset.forEach(row => console.log('  ', JSON.stringify(row)));
          // Traer todos
          const r2 = await pool.request().query(`
            SELECT * FROM ${table} WHERE empId IN (${empIds.join(',')})
          `);
          r2.recordset.forEach(row => console.log('  ', JSON.stringify(row)));
        }
      } catch (e) {
        // tabla no existe, ignorar
      }
    }
  }

  await pool.close();
}

run().catch(e => { console.error('ERROR:', e.message); process.exit(1); });
