# Módulo de préstamos

El módulo se desarrolla por separado de PedidosRay. No se conecta a la base de producción ni modifica `dbo.usuarios`.

## Estado

- Inicio de sesión con contraseñas almacenadas mediante `password_hash`.
- Configuración inicial de un administrador protegida por `PRESTAMOS_SETUP_KEY`; queda desactivada después de crear la cuenta.
- El administrador puede crear cuentas de prestatario; la contraseña temporal queda marcada para cambio obligatorio al primer ingreso.
- El formulario de nueva cuenta aparece cerrado inicialmente en el panel y se abre desde el botón "Nueva cuenta".
- Las contraseñas temporales y nuevas de prestatarios requieren al menos 6 caracteres; las de administrador mantienen el mínimo de 12. Los formularios de cambio de contraseña están protegidos con CSRF.
- El administrador puede registrar préstamos con capital, cuota mensual, tasa del 2% y primer vencimiento; ambos roles pueden consultar el saldo, los pagos y las cuotas vencidas pendientes.
- Solo se aceptan cuotas completas y se aplican a la cuota vencida más antigua. Si se paga después del vencimiento, el interés de esa cuota se condona, según lo acordado.
- Los comprobantes PDF/JPG/PNG (máximo 2 MB, según la configuración PHP local) son opcionales al registrar un pago, se guardan fuera del directorio público y solo se descargan con una sesión autorizada.
- Por defecto, los comprobantes se guardan en `%LOCALAPPDATA%\PedidosRay\Prestamos\Comprobantes`; `PRESTAMOS_RECEIPTS_DIR` puede cambiar la ubicación y debe apuntar fuera del directorio público.
- Las páginas protegidas vuelven a verificar la cuenta y su rol en la base.
- El prestatario se obtiene usando el ID de la sesión, no un ID enviado por el navegador. El administrador puede seleccionar entre prestatarios activos.
- Las cuentas locales y los préstamos de Jenny-Bryan y Esteban-Ronald ya están creados. El administrador registra los pagos y, opcionalmente, sus comprobantes desde el panel.
- `../database/prestamos_schema.sql` crea cinco tablas nuevas en `PrestamosDev` local.
- `../database/prestamos_azure_schema.sql` prepara las mismas tablas para la base Azure SQL; este script aún no se ha ejecutado en Azure.

## Requisitos para probar

1. PHP 8.3 con `PDO_SQLSRV`, Microsoft ODBC Driver 18 y una instancia local de SQL Server Express.
2. Variables de entorno en la misma terminal que inicia PHP:

   ```powershell
   $env:PRESTAMOS_ENV = "local"
   $env:PRESTAMOS_DB_SERVER = "localhost\SQLEXPRESS"
   $env:PRESTAMOS_DB_DATABASE = "PrestamosDev"
   $env:PRESTAMOS_DB_TRUSTED_CONNECTION = "1"
   $env:PRESTAMOS_SETUP_KEY = [guid]::NewGuid().ToString()
   Write-Host "Clave temporal de configuración: $env:PRESTAMOS_SETUP_KEY"
   php -S 127.0.0.1:8000 -t prestamos
   ```

   Si se usa autenticación SQL, configura `PRESTAMOS_DB_TRUSTED_CONNECTION = "0"` y proporciona `PRESTAMOS_DB_USERNAME` y `PRESTAMOS_DB_PASSWORD` en la terminal.

3. Abre `http://127.0.0.1:8000/setup.php` para crear el primer administrador; luego inicia sesión en `http://127.0.0.1:8000/`.

La cuenta de administrador local ya fue creada. `setup.php` queda desactivada cuando existe un administrador. La clave de configuración solo se necesita para crear la primera cuenta y no debe compartirse.

En `PRESTAMOS_ENV=local`, la conexión rechaza servidores que no sean locales. El servidor de desarrollo debe escuchar solo en `127.0.0.1`, no en una interfaz pública.

## Preparación para Azure (pendiente de ejecutar)

El módulo puede usar la conexión de Azure SQL que configura `config.php` para PedidosRay. Cuando `PRESTAMOS_ENV=azure`, también requiere que `DB_CONNECTION=sqlsrv`; reutiliza `AZURE_SQL_SERVER`, `AZURE_SQL_DATABASE`, `AZURE_SQL_USERNAME` y `AZURE_SQL_PASSWORD` ya configurados en App Service.

Antes de habilitar el módulo en App Service:

1. Revisa y ejecuta **una sola vez** `../database/prestamos_azure_schema.sql` en la base Azure SQL correcta. El script es aditivo y no modifica las tablas existentes, pero no transfiere los registros locales.
2. Crea un contenedor de Azure Blob Storage con acceso público deshabilitado. Guarda en App Service Settings:
   - `PRESTAMOS_ENV=azure`
   - `PRESTAMOS_RECEIPT_STORAGE=azure_blob`
   - `PRESTAMOS_BLOB_CONTAINER_URL=https://<cuenta>.blob.core.windows.net/<contenedor>`
   - `PRESTAMOS_BLOB_SAS_TOKEN` con un SAS HTTPS del contenedor que permita leer, crear, escribir y borrar (permisos `r`, `c`, `w`, `d`). No habilites `list` si no hace falta y no guardes el SAS en el repositorio. El código usa este SAS solo desde el servidor y no lo envía al navegador.
3. Configura temporalmente `PRESTAMOS_SETUP_KEY` con un valor largo y aleatorio en App Service Settings. Por HTTPS, abre `/prestamos/setup.php` para crear el administrador de Azure; luego elimina `PRESTAMOS_SETUP_KEY`. No reutilices ni copies contraseñas temporales de desarrollo.
4. Verifica inicio de sesión, aislamiento entre prestatarios, registro de un pago y carga/descarga de un comprobante antes de anunciar el módulo.

Los usuarios, préstamos, pago y comprobante que existen localmente **no se copian** con el script de esquema. Deben crearse o migrarse por separado de forma segura antes del uso real. El flujo de despliegue actual publica el sitio completo en el slot Production al publicar en `main`; no publiques hasta validar el paquete y coordinar el cambio. Todavía no se ha ejecutado ningún cambio en Azure.

## Reglas del módulo

- Las cuentas son independientes de las de PedidosRay.
- Cada prestatario solo puede consultar su propio perfil; el administrador puede consultar ambas cuentas. La autorización se valida en PHP, no solo en la interfaz.
- El administrador debe entregar las contraseñas temporales por un medio seguro. No uses la contraseña de configuración para cuentas de prestatario.
- El interés de una cuota pagada después de su vencimiento se condona; en una cuota pagada a tiempo, se calcula al 2% mensual sobre el saldo antes del pago.

No habilites el módulo en Azure antes de completar la preparación anterior y validar el despliegue.
