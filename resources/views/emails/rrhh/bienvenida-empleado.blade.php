<!DOCTYPE html>
<html lang="es" xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:v="urn:schemas-microsoft-com:vml">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
  <meta name="color-scheme" content="light dark" />
  <meta name="supported-color-schemes" content="light dark" />
  <title>Bienvenida Cadejo</title>
  <!--[if mso]>
  <noscript>
    <xml><o:OfficeDocumentSettings><o:PixelsPerInch>96</o:PixelsPerInch></o:OfficeDocumentSettings></xml>
  </noscript>
  <![endif]-->
  <style>
    body { margin:0; padding:0; }
    table { border-collapse:collapse; }
    img { border:0; display:block; }

    @media (prefers-color-scheme: dark) {
      .body-bg    { background:#1c1917 !important; }
      .card-bg    { background:#292524 !important; }
      .body-text  { color:#d6d3d1 !important; }
      .sub-text   { color:#a8a29e !important; }
      .cred-box   { background:#1c1917 !important; border:1px solid #44403c !important; }
      .cred-label { color:#a8a29e !important; }
      .cred-value { color:#f5f5f4 !important; }
      .warn-box   { background:#451a03 !important; border-left:4px solid #f59e0b !important; }
      .warn-text  { color:#fde68a !important; }
      .feat-box   { background:#1c1917 !important; border:1px solid #44403c !important; }
      .feat-text  { color:#d6d3d1 !important; }
      .foot-sub   { color:#78716c !important; }
    }

    [data-ogsc] .body-bg    { background:#1c1917 !important; }
    [data-ogsc] .card-bg    { background:#292524 !important; }
    [data-ogsc] .body-text  { color:#d6d3d1 !important; }
    [data-ogsc] .sub-text   { color:#a8a29e !important; }
    [data-ogsc] .cred-box   { background:#1c1917 !important; border:1px solid #44403c !important; }
    [data-ogsc] .cred-label { color:#a8a29e !important; }
    [data-ogsc] .cred-value { color:#f5f5f4 !important; }
    [data-ogsc] .warn-box   { background:#451a03 !important; border-left:4px solid #f59e0b !important; }
    [data-ogsc] .warn-text  { color:#fde68a !important; }
    [data-ogsc] .feat-box   { background:#1c1917 !important; border:1px solid #44403c !important; }
    [data-ogsc] .feat-text  { color:#d6d3d1 !important; }
    [data-ogsc] .foot-sub   { color:#78716c !important; }
  </style>
</head>
<body class="body-bg" style="margin:0;padding:0;background:#f5f0e8;font-family:'Helvetica Neue',Helvetica,Arial,sans-serif;">

<table width="100%" cellpadding="0" cellspacing="0" class="body-bg" style="background:#f5f0e8;padding:32px 16px;">
  <tr><td align="center">
    <table width="100%" cellpadding="0" cellspacing="0" class="card-bg" style="max-width:580px;background:#ffffff;border-radius:12px;overflow:hidden;box-shadow:0 4px 24px rgba(0,0,0,0.12);">

      {{-- Header --}}
      <tr>
        <td style="background:#1a1a1a;padding:32px 48px;text-align:center;">
          <img src="https://cadejo-storage.s3.us-east-2.amazonaws.com/emails/cadejol0g0.png" alt="Cadejo" width="80" style="display:block;margin:0 auto 16px;border-radius:50%;" />
          <p style="margin:0 0 6px 0;color:#f59e0b;font-size:11px;letter-spacing:3px;text-transform:uppercase;font-weight:600;">Cadejo Brewing Company</p>
          <h1 style="margin:0;color:#ffffff;font-size:22px;font-weight:700;letter-spacing:1px;">Gestión de Talento</h1>
        </td>
      </tr>

      {{-- Banner bienvenida --}}
      <tr>
        <td style="background:#15803d;padding:14px 48px;text-align:center;">
          <p style="margin:0;color:#ffffff;font-size:14px;font-weight:600;letter-spacing:1px;text-transform:uppercase;">¡Bienvenido/a al equipo!</p>
        </td>
      </tr>

      {{-- Saludo --}}
      <tr>
        <td class="card-bg" style="background:#ffffff;padding:32px 40px 10px;">
          <p class="body-text" style="margin:0 0 14px;color:#333333;font-size:16px;line-height:1.6;">
            Hola, <strong>{{ $nombreEmpleado }}</strong>
          </p>
          <p class="sub-text" style="margin:0 0 8px;color:#555555;font-size:15px;line-height:1.65;">
            Tu cuenta de acceso al portal de Talento Humano ha sido creada. A continuación encontrarás tus credenciales de ingreso:
          </p>
        </td>
      </tr>

      {{-- Credenciales --}}
      <tr>
        <td class="card-bg" style="background:#ffffff;padding:10px 40px;">
          <table width="100%" cellpadding="0" cellspacing="0" class="cred-box" style="background:#f9fafb;border:1px solid #e5e7eb;border-radius:8px;overflow:hidden;">
            <tr>
              <td style="padding:16px 18px 8px;">
                <p class="cred-label" style="margin:0 0 2px;color:#6b7280;font-size:11px;text-transform:uppercase;letter-spacing:1px;font-weight:600;">Usuario (correo electrónico)</p>
                <p class="cred-value" style="margin:0;color:#111827;font-size:16px;font-weight:700;letter-spacing:0.3px;">{{ $emailEmpleado }}</p>
              </td>
            </tr>
            <tr>
              <td style="padding:8px 18px 16px;border-top:1px solid #f3f4f6;">
                <p class="cred-label" style="margin:0 0 6px;color:#6b7280;font-size:11px;text-transform:uppercase;letter-spacing:1px;font-weight:600;">Contraseña temporal</p>
                <table cellpadding="0" cellspacing="0">
                  <tr>
                    <td style="background:#1a1a1a;border-radius:6px;padding:10px 20px;">
                      <p style="margin:0;color:#f59e0b;font-size:20px;font-weight:700;letter-spacing:4px;font-family:'Courier New',Courier,monospace;text-transform:none;">{{ $passwordTemporal }}</p>
                    </td>
                  </tr>
                </table>
              </td>
            </tr>
          </table>
        </td>
      </tr>

      {{-- Aviso cambio de contraseña --}}
      <tr>
        <td class="card-bg" style="background:#ffffff;padding:16px 40px 10px;">
          <table width="100%" cellpadding="0" cellspacing="0">
            <tr>
              <td class="warn-box" style="background:#fff8ec;border-left:4px solid #f59e0b;border-radius:4px;padding:14px 18px;">
                <p class="warn-text" style="margin:0;color:#7a5000;font-size:13px;line-height:1.6;">
                  <strong>Importante:</strong> Al ingresar por primera vez, el sistema te pedirá que cambies tu contraseña. Elige una contraseña segura y no la compartas con nadie.
                </p>
              </td>
            </tr>
          </table>
        </td>
      </tr>

      {{-- ¿Qué puedes hacer? --}}
      <tr>
        <td class="card-bg" style="background:#ffffff;padding:16px 40px 10px;">
          <p class="body-text" style="margin:0 0 12px;color:#333333;font-size:14px;font-weight:600;">¿Qué puedes hacer en el portal?</p>
          <table width="100%" cellpadding="0" cellspacing="0">
            <tr>
              <td class="feat-box" style="background:#f9fafb;border:1px solid #e5e7eb;border-radius:8px;padding:14px 18px;">
                <table width="100%" cellpadding="0" cellspacing="0">
                  <tr>
                    <td style="padding:4px 0;">
                      <p class="feat-text" style="margin:0;color:#374151;font-size:13px;line-height:1.6;">
                        <span style="color:#f59e0b;font-weight:700;margin-right:8px;">•</span>
                        <strong>Solicitudes de permiso</strong> — Registra y da seguimiento a tus permisos laborales
                      </p>
                    </td>
                  </tr>
                  <tr>
                    <td style="padding:4px 0;">
                      <p class="feat-text" style="margin:0;color:#374151;font-size:13px;line-height:1.6;">
                        <span style="color:#f59e0b;font-weight:700;margin-right:8px;">•</span>
                        <strong>Incapacidades</strong> — Reporta y adjunta documentación de incapacidades médicas
                      </p>
                    </td>
                  </tr>
                  <tr>
                    <td style="padding:4px 0;">
                      <p class="feat-text" style="margin:0;color:#374151;font-size:13px;line-height:1.6;">
                        <span style="color:#f59e0b;font-weight:700;margin-right:8px;">•</span>
                        <strong>Vacaciones</strong> — Consulta tus días disponibles y solicita tus vacaciones
                      </p>
                    </td>
                  </tr>
                  <tr>
                    <td style="padding:4px 0;">
                      <p class="feat-text" style="margin:0;color:#374151;font-size:13px;line-height:1.6;">
                        <span style="color:#f59e0b;font-weight:700;margin-right:8px;">•</span>
                        <strong>Mi expediente</strong> — Consulta tu información personal y laboral
                      </p>
                    </td>
                  </tr>
                </table>
              </td>
            </tr>
          </table>
        </td>
      </tr>

      {{-- Botón acceder --}}
      <tr>
        <td class="card-bg" style="background:#ffffff;padding:24px 40px 32px;text-align:center;">
          <table cellpadding="0" cellspacing="0" align="center">
            <tr>
              <td style="background:#f59e0b;border-radius:8px;padding:14px 40px;">
                <a href="{{ $portalUrl }}" style="color:#1a1a1a;font-size:15px;font-weight:700;text-decoration:none;display:inline-block;letter-spacing:0.3px;">Acceder al Portal</a>
              </td>
            </tr>
          </table>
          <p class="sub-text" style="margin:12px 0 0;color:#9ca3af;font-size:12px;">{{ $portalUrl }}</p>
        </td>
      </tr>

      {{-- Footer --}}
      <tr>
        <td style="background:#1a1a1a;padding:24px 40px;text-align:center;">
          <p style="margin:0 0 4px;color:#f59e0b;font-size:12px;font-weight:600;">Cadejo Brewing Company</p>
          <p class="foot-sub" style="margin:0;color:#6b7280;font-size:11px;">Este correo fue generado automáticamente por el módulo de Gestión de Talento.</p>
        </td>
      </tr>

    </table>
  </td></tr>
</table>
</body>
</html>
