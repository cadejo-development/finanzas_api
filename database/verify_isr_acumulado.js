/**
 * Verifica si el ISR acumulado mensual (renta(Q1+Q2) - renta_Q1) reproduce
 * los valores de col22 "RENTA MES" del Excel RRHH para los empleados con diff.
 */
require('dotenv').config({ path: require('path').join(__dirname, '..', '.env') });
const { Client } = require('pg');
const pg = new Client({ host: process.env.DB_HOST, port:5432, database:'rrhh_db', user:process.env.DB_USERNAME, password:process.env.DB_PASSWORD, ssl:{rejectUnauthorized:false} });

pg.connect().then(async () => {
  // Tabla de renta quincenal
  const rt = await pg.query(`SELECT desde, hasta, cuota_fija, porcentaje, sobre_exceso_de FROM planilla_tabla_renta WHERE activo=true ORDER BY desde`);
  console.log('=== TABLA RENTA ===');
  rt.rows.forEach(r => console.log(JSON.stringify(r)));

  // Datos Q1 de los empleados con diff ISR
  const codigos = ['1035','1401','1635','1703','1708','1824','2187','2213','2277','2280','2347','2353','2416','2563','2689','2701'];
  const q1 = await pg.query(`
    SELECT e.codigo, pl.renta as renta_q1, pl.isss_empleado as isss_q1,
           (pl.salario_proporcional
            + COALESCE(pl.bonificaciones,0)
            + COALESCE(pl.monto_horas_extras,0)
            + COALESCE(pl.monto_nocturnidades,0)
            + COALESCE(pl.salario_asueto,0)
            + COALESCE(pl.vacaciones,0)
            + COALESCE(pl.comisiones,0)
            + COALESCE(pl.otros_ingresos,0)
            - pl.afp_empleado - pl.isss_empleado) AS base_renta_q1
    FROM planilla_lineas pl
    JOIN empleados e ON e.id=pl.empleado_id
    JOIN planillas p ON p.id=pl.planilla_id
    WHERE p.anio=2026 AND p.mes=11 AND p.quincena=1
      AND p.tipo_planilla='salarios' AND pl.estado='activo'
      AND e.codigo = ANY($1)
    ORDER BY e.codigo::int
  `, [codigos]);

  // Datos Q2 actuales
  const q2 = await pg.query(`
    SELECT e.codigo, pl.renta as renta_q2_db,
           (pl.salario_proporcional
            + COALESCE(pl.bonificaciones,0)
            + COALESCE(pl.monto_horas_extras,0)
            + COALESCE(pl.monto_nocturnidades,0)
            + COALESCE(pl.salario_asueto,0)
            + COALESCE(pl.vacaciones,0)
            + COALESCE(pl.comisiones,0)
            + COALESCE(pl.otros_ingresos,0)
            - pl.afp_empleado - pl.isss_empleado) AS base_renta_q2
    FROM planilla_lineas pl
    JOIN empleados e ON e.id=pl.empleado_id
    WHERE pl.planilla_id=11 AND pl.estado='activo'
      AND e.codigo = ANY($1)
    ORDER BY e.codigo::int
  `, [codigos]);

  // Tabla mensual (misma lógica que calcularRentaQ2 en PHP)
  function calcularRentaMensual(base) {
    if (base <= 550.00) return 0;
    if (base <= 895.24) {
      const rawCents = (base - 550.00) * 0.10 * 100;
      return Math.round((17.67 + Math.ceil(rawCents) / 100) * 100) / 100;
    }
    if (base <= 2038.10) {
      const rawCents = (base - 895.24) * 0.20 * 100;
      return Math.round((60.00 + Math.ceil(rawCents) / 100) * 100) / 100;
    }
    const rawCents = (base - 2038.10) * 0.30 * 100;
    return Math.round((288.58 + Math.ceil(rawCents) / 100) * 100) / 100;
  }

  // RRHH Excel col22 values (from analisis output):
  const rrhhISR = {
    '1035': 19.33, '1401': 25.85, '1635': 0.00, '1703': 7.14, '1708': -9.04,
    '1824': 0.00, '2187': -17.13, '2213': 3.77, '2277': -14.36, '2280': -16.15,
    '2347': -10.99, '2353': 18.11, '2416': 0.00, '2563': 37.88, '2689': 0.00, '2701': 21.59
  };

  const q1Map = {};
  q1.rows.forEach(r => q1Map[r.codigo] = r);
  const q2Map = {};
  q2.rows.forEach(r => q2Map[r.codigo] = r);

  console.log('\n=== VERIFICACIÓN ISR ACUMULADO (tabla mensual) ===');
  console.log('Cod  | Base_Q1  | Renta_Q1 | Base_Q2  | ISR_mes      | Q2_acum | RRHH_col22 | Match');

  for (const cod of codigos) {
    const r1 = q1Map[cod];
    const r2 = q2Map[cod];
    if (!r1 || !r2) { console.log(`${cod}: SIN DATOS Q1 O Q2`); continue; }

    const bq1 = parseFloat(r1.base_renta_q1);
    const bq2 = parseFloat(r2.base_renta_q2);
    const rentaQ1 = parseFloat(r1.renta_q1);

    const isrMes = calcularRentaMensual(bq1 + bq2);
    const isrQ2acum = Math.round((isrMes - rentaQ1) * 100) / 100;
    const rrhhVal = rrhhISR[cod] !== undefined ? rrhhISR[cod] : null;
    if (rrhhVal === null) { console.log(`${cod}: SIN DATO RRHH`); continue; }
    const diff = isrQ2acum - rrhhVal;
    const match = Math.abs(diff) <= 0.05 ? '✓' : `✗ diff=${diff.toFixed(2)}`;

    console.log(`${cod} | ${bq1.toFixed(2).padEnd(8)} | ${rentaQ1.toFixed(2).padEnd(8)} | ${bq2.toFixed(2).padEnd(8)} | ${isrMes.toFixed(2).padEnd(12)} | ${isrQ2acum.toFixed(2).padEnd(7)} | ${rrhhVal.toFixed(2).padEnd(10)} | ${match}`);
  }

  await pg.end();
}).catch(e => console.error(e.message));
