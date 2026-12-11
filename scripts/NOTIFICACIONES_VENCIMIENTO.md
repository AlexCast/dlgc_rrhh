# Alertas de vencimiento de contratos y egresos

El proceso `notify_contract_expirations.php` revisa diariamente las fechas de fin
de contrato (`t_contratos_empleados.fecha_fin_puesto`) y las fechas futuras de
egreso (`t_empleados.fecha_egreso`). Envía avisos cuando faltan 3 días, 1 día o
cuando la fecha es el día actual, usando la zona horaria `America/Bogota`.

Los destinatarios son usuarios activos, con correo verificado, que tienen acceso
RBAC al módulo 27 (por rol o asignación directa). Los correos incluyen los datos
del evento y un enlace a la bandeja de RRHH.

## Base de datos

En bases existentes, aplicar una sola vez:

```text
mariadb -u USUARIO -p NOMBRE_BD < scripts/inserts/alter_tabla_alertas_vencimiento_rrhh.sql
```

La tabla de seguimiento registra cada aviso por evento, fecha, destinatario y
anticipación. Evita reenviar avisos aceptados por el proveedor, reintenta los
fallidos en ejecuciones posteriores mientras la fecha siga vigente y cancela
avisos pendientes si cambia la fecha o el destinatario pierde acceso.

## Ejecución manual

Desde la raíz del proyecto:

```text
php scripts/notify_contract_expirations.php
```

El proceso solo puede ejecutarse por CLI y usa la configuración `.env` habitual
del proyecto. Los errores se registran en el log de PHP y producen código de
salida distinto de cero.

## Programación diaria en Ubuntu

Configurar el cron del usuario que tenga acceso a PHP y al proyecto. Ejemplo
para las 7:00 a. m.:

```cron
0 7 * * * /usr/bin/php /var/www/html/dlgc_rrhh/scripts/notify_contract_expirations.php >> /var/log/dlgc_rrhh_vencimientos.log 2>&1
```

Ajustar las rutas al despliegue. PHP establece `America/Bogota` para el cálculo
de fechas. La hora de disparo de cron usa la zona configurada en el servidor;
si difiere de Colombia, configurar la zona del host o la opción `CRON_TZ`
compatible con la versión instalada de cron.

## Programación diaria en Windows

En el Programador de tareas, crear una tarea diaria a las 7:00 a. m.:

- **Programa:** ruta completa a `php.exe` (por ejemplo, `C:\php\php.exe`).
- **Argumentos:** ruta completa a `scripts\notify_contract_expirations.php`.
- **Iniciar en:** raíz del proyecto.

La conexión, el `.env` y la configuración del proveedor de correo deben estar
disponibles para la cuenta que ejecuta la tarea. Un bloqueo nombrado de MariaDB
evita que dos ejecuciones concurrentes procesen los mismos avisos.

## Pruebas

```text
php tests/test_contract_expiry_notifier.php
```
