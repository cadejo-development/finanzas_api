/**
 * crear_odd_faltantes.js
 * Crea las órdenes de descuento que existen en el Excel de RRHH pero no en el sistema.
 * También crea el acreedor "Otros Descuentos" si no existe, y corrige ODD#14 de Orellana.
 *
 * Uso: node database/crear_odd_faltantes.js [--dry-run]
 */
require('dotenv').config({ path: require('path').join(__dirname, '..', '.env') });
const { Pool } = require('pg');

const DRY_RUN = process.argv.includes('--dry-run');
const NOW = new Date();

const pgCore = new Pool({
  host: process.env.DB_HOST, port: Number(process.env.DB_PORT) || 5432,
  database: process.env.DB_DATABASE, user: process.env.DB_USERNAME,
  password: process.env.DB_PASSWORD, ssl: { rejectUnauthorized: false },
});

function log(msg) { console.log(`[${new Date().toISOString()}] ${msg}`); }
function sep(t) { console.log(`\n${'═'.repeat(60)}\n  ${t}\n${'═'.repeat(60)}`); }

// ── Mapeo códigos de empleado a emp_id (ya conocido de check_odd_pgsql.js) ──
const EMP_ID = {
  '1027': 7,    // Carlos Ernesto De Paz
  '1083': 12,   // Oscar René Orellana
  '1810': 61,   // Diego Bolaños
  '2181': 129,  // Guillermo Ventura
  '2253': 162,  // Mario Soriano
  '2556': 647,  // Enrique Garcia
  '2563': 1272, // Kevin Granados
  '2597': 1306, // Alejandro Cabezas
  '2631': 1340, // Nelson Serrano
};

async function run() {
  if (DRY_RUN) log('=== DRY-RUN ===');

  // ── Estado "Activa" ─────────────────────────────────────────────────────────
  const { rows: [estadoActiva] } = await pgCore.query(
    `SELECT id FROM estados_orden_descuento WHERE nombre = 'Activa' LIMIT 1`
  );
  if (!estadoActiva) { log('ERROR: no se encontró estado Activa'); process.exit(1); }
  const estadoActivaId = estadoActiva.id;
  log(`Estado Activa: id=${estadoActivaId}`);

  // ── 1. Buscar/crear acreedor "Otros Descuentos" ─────────────────────────────
  sep('1. Acreedor Otros Descuentos');
  let otrosDescAcreedorId;
  const { rows: [acrExist] } = await pgCore.query(
    `SELECT id FROM acreedores WHERE UPPER(nombre) LIKE '%OTROS DESCUENTOS%' LIMIT 1`
  );
  if (acrExist) {
    otrosDescAcreedorId = acrExist.id;
    log(`Ya existe: id=${otrosDescAcreedorId}`);
  } else {
    log('Creando acreedor "Otros Descuentos"...');
    if (!DRY_RUN) {
      const { rows: [nuevo] } = await pgCore.query(
        `INSERT INTO acreedores (tipo_acreedor_id, nombre, activo, created_at, updated_at)
         VALUES (5, 'Otros Descuentos', true, $1, $1)
         RETURNING id`,
        [NOW]
      );
      otrosDescAcreedorId = nuevo.id;
    } else {
      otrosDescAcreedorId = 99; // placeholder dry-run
    }
    log(`Creado con id=${otrosDescAcreedorId}`);
  }

  // ── 2. Acreedor Banco Agrícola (id=1 ya existe) ─────────────────────────────
  const BANCO_AGRICOLA_ID = 1;
  const BANCO_CUSCATLAN_ID = 4;
  const BANCO_AMERICA_CENTRAL_ID = 13;

  // ── 3. Fecha inicio: 2026-11-01 (período Q1 noviembre) ───────────────────────
  const FECHA_INICIO = '2026-11-01';
  const FECHA_FIN    = null; // indefinida

  // ── ODD a crear ──────────────────────────────────────────────────────────────
  // Formato: { codigo, acreedorId, montoQ1, montoQ2, referencia, notas }
  const ODDS_NUEVAS = [
    // 1027 Carlos Ernesto De Paz — Banco Agrícola $157 Q1/Q2
    {
      codigo: '1027', acreedorId: BANCO_AGRICOLA_ID,
      montoQ1: 157.00, montoQ2: 157.00,
      referencia: null, notas: 'Creada desde comparativo Excel RRHH Nov 2026 Q1',
    },
    // 1810 Diego Bolaños — ODD América Central venció jun-2026; nueva $85 Q1/Q2
    {
      codigo: '1810', acreedorId: BANCO_AMERICA_CENTRAL_ID,
      montoQ1: 85.00, montoQ2: 85.00,
      referencia: null, notas: 'ODD previa #31 venció 2026-06-01; renovada desde comparativo Excel RRHH Nov 2026',
    },
    // 1810 Diego Bolaños — Otro Descuento $41.25 Q1/Q2
    {
      codigo: '1810', acreedorId: otrosDescAcreedorId,
      montoQ1: 41.25, montoQ2: 41.25,
      referencia: null, notas: 'Creada desde comparativo Excel RRHH Nov 2026 Q1',
    },
    // 2181 Guillermo Ventura — Otro Descuento $45 Q1/Q2
    {
      codigo: '2181', acreedorId: otrosDescAcreedorId,
      montoQ1: 45.00, montoQ2: 45.00,
      referencia: null, notas: 'Creada desde comparativo Excel RRHH Nov 2026 Q1',
    },
    // 2253 Mario Soriano — Otro Descuento $45 Q1/Q2
    {
      codigo: '2253', acreedorId: otrosDescAcreedorId,
      montoQ1: 45.00, montoQ2: 45.00,
      referencia: null, notas: 'Creada desde comparativo Excel RRHH Nov 2026 Q1',
    },
    // 2556 Enrique Garcia — Otro Descuento $40 Q1/Q2
    {
      codigo: '2556', acreedorId: otrosDescAcreedorId,
      montoQ1: 40.00, montoQ2: 40.00,
      referencia: null, notas: 'Creada desde comparativo Excel RRHH Nov 2026 Q1',
    },
    // 2563 Kevin Granados — Otro Descuento $38.75 Q1/Q2
    {
      codigo: '2563', acreedorId: otrosDescAcreedorId,
      montoQ1: 38.75, montoQ2: 38.75,
      referencia: null, notas: 'Creada desde comparativo Excel RRHH Nov 2026 Q1',
    },
    // 2597 Alejandro Cabezas — Otro Descuento $36.25 Q1/Q2
    {
      codigo: '2597', acreedorId: otrosDescAcreedorId,
      montoQ1: 36.25, montoQ2: 36.25,
      referencia: null, notas: 'Creada desde comparativo Excel RRHH Nov 2026 Q1',
    },
    // 2631 Nelson Serrano — Otro Descuento $32.50 Q1/Q2
    {
      codigo: '2631', acreedorId: otrosDescAcreedorId,
      montoQ1: 32.50, montoQ2: 32.50,
      referencia: null, notas: 'Creada desde comparativo Excel RRHH Nov 2026 Q1',
    },
  ];

  sep('2. Crear ODD faltantes');
  let creadas = 0;
  for (const o of ODDS_NUEVAS) {
    const empId = EMP_ID[o.codigo];
    if (!empId) { log(`  SKIP: código ${o.codigo} no mapeado`); continue; }

    // Verificar si ya existe una ODD activa igual para este empleado/acreedor
    const { rows: yaExiste } = await pgCore.query(`
      SELECT od.id FROM ordenes_descuento od
      JOIN estados_orden_descuento e ON e.id = od.estado_id
      WHERE od.empleado_id = $1
        AND od.acreedor_id = $2
        AND e.nombre = 'Activa'
        AND od.fecha_inicio >= '2026-11-01'
    `, [empId, o.acreedorId]);

    if (yaExiste.length > 0) {
      log(`  SKIP emp_id=${empId} acreedor=${o.acreedorId}: ya existe ODD#${yaExiste[0].id}`);
      continue;
    }

    log(`  CREATE emp_id=${empId} (cod ${o.codigo}) acreedor_id=${o.acreedorId} q1=$${o.montoQ1} q2=$${o.montoQ2}`);
    if (!DRY_RUN) {
      const { rows: [ins] } = await pgCore.query(`
        INSERT INTO ordenes_descuento
          (empleado_id, acreedor_id, estado_id, monto_q1, monto_q2, referencia, fecha_inicio, fecha_fin, notas, aud_usuario, created_at, updated_at)
        VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, 'sistema', $10, $10)
        RETURNING id
      `, [empId, o.acreedorId, estadoActivaId, o.montoQ1, o.montoQ2, o.referencia, FECHA_INICIO, FECHA_FIN, o.notas, NOW]);
      log(`    → id=${ins.id}`);
    }
    creadas++;
  }
  log(`\n  ODD creadas: ${creadas}`);

  // ── 4. Corregir ODD#14 Orellana: cambiar Prestafacil → Banco Cuscatlán ──────
  sep('3. Corregir ODD#14 Orellana (1083): Prestafacil → Banco Cuscatlán');
  const { rows: [odd14] } = await pgCore.query(
    `SELECT od.id, a.nombre AS acreedor FROM ordenes_descuento od
     JOIN acreedores a ON a.id = od.acreedor_id
     WHERE od.id = 14`
  );
  if (!odd14) {
    log('  ODD#14 no encontrada');
  } else {
    log(`  ODD#14: acreedor actual = "${odd14.acreedor}"`);
    if (odd14.acreedor.toLowerCase().includes('prestafacil')) {
      log(`  Cambiando a Banco Cuscatlán (id=${BANCO_CUSCATLAN_ID})...`);
      if (!DRY_RUN) {
        await pgCore.query(
          `UPDATE ordenes_descuento SET acreedor_id = $1, updated_at = $2 WHERE id = 14`,
          [BANCO_CUSCATLAN_ID, NOW]
        );
      }
      log('  OK');
    } else {
      log('  Acreedor no es Prestafacil — no se toca');
    }
  }

  // ── Resumen final ────────────────────────────────────────────────────────────
  sep('Resumen');
  const { rows: oddsFinales } = await pgCore.query(`
    SELECT od.id, od.empleado_id, e.codigo, a.nombre AS acreedor,
           od.monto_q1, od.monto_q2, es.nombre AS estado
    FROM ordenes_descuento od
    JOIN empleados e ON e.id = od.empleado_id
    JOIN acreedores a ON a.id = od.acreedor_id
    JOIN estados_orden_descuento es ON es.id = od.estado_id
    WHERE od.empleado_id = ANY($1)
    ORDER BY e.codigo::int, od.id
  `, [Object.values(EMP_ID)]);
  oddsFinales.forEach(o =>
    log(`  cod=${o.codigo} emp_id=${o.empleado_id} ODD#${o.id}  ${o.acreedor}  q1=$${o.monto_q1} q2=$${o.monto_q2}  [${o.estado}]`)
  );

  await pgCore.end();
  if (DRY_RUN) log('\n(dry-run — sin cambios reales)');
}

run().catch(e => { console.error('ERROR:', e.message); process.exit(1); });
