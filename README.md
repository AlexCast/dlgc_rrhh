# DLGC RRHH — Portal de Recursos Humanos

Portal web de Recursos Humanos para **Distribuciones La Gran Cacharrería**: autenticación, control de acceso basado en roles (RBAC), gestión de empleados, contratos, nómina, afiliaciones, solicitudes de permisos y vacaciones, comunicados internos, gestión documental y SST.

Monolito modular **PHP + MariaDB**, sin framework MVC formal. La lógica de negocio transaccional vive en **funciones y procedimientos almacenados** de MariaDB; PHP actúa como capa de presentación, seguridad y orquestación.

---

## Tabla de contenidos

1. [Stack tecnológico](#stack-tecnológico)
2. [Requisitos previos](#requisitos-previos)
3. [Arquitectura](#arquitectura)
4. [Modelo de seguridad](#modelo-de-seguridad)
5. [Configuración](#configuración)
6. [Instalación y puesta en marcha](#instalación-y-puesta-en-marcha)
7. [Mapa de módulos](#mapa-de-módulos)
8. [Guías de operación comunes](#guías-de-operación-comunes)
   - [Reconstruir funciones almacenadas](#reconstruir-funciones-almacenadas)
   - [Crear el usuario administrador](#crear-el-usuario-administrador)
   - [Banear o eliminar un usuario](#banear-o-eliminar-un-usuario)
   - [Restaurar un usuario baneado](#restaurar-un-usuario-baneado)
   - [Agregar festivos del calendario colombiano](#agregar-festivos-del-calendario-colombiano)
   - [Administrar festivos de empresa](#administrar-festivos-de-empresa)
   - [Restaurar una base de datos desde cero](#restaurar-una-base-de-datos-desde-cero)
9. [Convenciones de desarrollo](#convenciones-de-desarrollo)
10. [Almacenamiento de archivos](#almacenamiento-de-archivos)
11. [Correo multi-proveedor](#correo-multi-proveedor)
12. [Deuda técnica conocida](#deuda-técnica-conocida)
13. [Documentación relacionada](#documentación-relacionada)

---

## Stack tecnológico

| Capa | Tecnología |
|------|-----------|
| Backend | PHP 8+ (mixto procedural/OO, `declare(strict_types=1)` en guards y endpoints) |
| Base de datos | **MariaDB** (migrado desde PostgreSQL; ver [migracion_a_mariadb.md](migracion_a_mariadb.md)) |
| Acceso a datos | PDO con sentencias preparadas nativas (`ATTR_EMULATE_PREPARES = false`) |
| Servidor web | Apache 2.4 ([.htaccess](.htaccess)) |
| Correo | APIs REST multi-proveedor (Brevo → Resend → MailerSend) con conmutación por fallo |
| Excel / PDF | `phpoffice/phpspreadsheet`, `dompdf/dompdf` (ver [composer.json](composer.json)) |
| Frontend | HTML5 / CSS3 / JavaScript vanilla + FontAwesome (sin framework ni build step) |
| Scripts auxiliares | Python 3 (`scripts/*.py`) y PowerShell (`scripts/*.ps1`) |

> La DB se llama `db_dlgc_rrhh` y escucha en `127.0.0.1:3306`. PostgreSQL ya no está en uso.

---

## Requisitos previos

- **PHP 8+** con las extensiones `pdo_mysql`, `curl`, `gd` y `mbstring`.
- **MariaDB** (probado con 13.x) con el cliente de línea de comandos `mariadb` (o `mysql`) en el `PATH`.
- **Apache 2.4** con `mod_rewrite` y `mod_headers` habilitados.
- **Composer** para instalar las dependencias de PHP.
- **PowerShell** (para los scripts `*.ps1`) en Windows; `bash` para los equivalentes `*.sh`.

---

## Arquitectura

Monolito organizado por responsabilidad:

| Carpeta | Responsabilidad |
|---------|----------------|
| [`app/`](app/) | Endpoints, guards de seguridad (`auth_guard.php`, `src_guard.php`, `csrf_guard.php`), helpers y conexión |
| [`templates/`](templates/) | Vistas PHP que generan HTML; [`templates/partials/`](templates/partials/) para sidebar/nav |
| [`src/<dominio>/`](src/) | CRUDs administrativos por entidad (usuarios, roles, empleados, nómina, etc.) |
| [`assets/`](assets/) | CSS / JS / imágenes / fuentes estáticas |
| [`scripts/`](scripts/) | Esquema SQL, funciones almacenadas, triggers, seeds, migraciones y utilidades |
| [`config/`](config/) | Configuración de correo, storage y Turnstile (los `*.php` reales están en `.gitignore`; solo se versionan los `.example`) |
| [`tests/`](tests/) | Pruebas unitarias/aisladas |
| [`vendor/`](vendor/) | Dependencias de Composer |

### Flujo de una petición protegida

```
navegador → auth_guard.php   (sesión, user-agent, inactividad, sesión única, CSRF)
          → src_guard.php    (permiso por módulo/acción: crear/actualizar/eliminar/restaurar)
          → endpoint app/ o src/<dominio>/*.php
          → función almacenada (auditoría y soft delete vía triggers)
```

La lógica transaccional **no** se reimplementa en PHP cuando existe una función `fun_*`: PHP se limita a validar, sanitizar y llamar la función.

---

## Modelo de seguridad

- **Autenticación:** [`app/auth_guard.php`](app/auth_guard.php) valida sesión, huella de `User-Agent`, inactividad (10 minutos) y token CSRF; carga permisos en `$_SESSION['permisos']`.
- **Sesión única:** [`app/helpers/SessionManager.php`](app/helpers/SessionManager.php) registra en `t_sesiones` el token de la sesión activa; iniciar sesión con la misma cuenta en otro navegador invalida la sesión anterior.
- **Autorización:** [`app/src_guard.php`](app/src_guard.php) valida el acceso a un módulo y a una acción concreta (`crear`, `actualizar`, `eliminar`, `restaurar`). Cada endpoint de `src/` declara `$moduleId` y `$requiredAction`.
- **CSRF:** [`app/csrf_guard.php`](app/csrf_guard.php). Todo formulario POST debe incluir `<?php echo csrf_input(); ?>` y todo endpoint POST debe llamar `csrf_validate()` antes de mutar. El token se valida con `hash_equals` y se regenera tras el login.
- **RBAC:** permisos indexados por `id_modulo` en `$_SESSION['permisos']`, con claves `permiso_crear`, `permiso_actualizar`, `permiso_eliminar`, `permiso_restaurar`.
- **Turnstile:** Cloudflare Turnstile en login y registro, validado server-side en [`app/helpers/TurnstileHelper.php`](app/helpers/TurnstileHelper.php). Si falta el secreto o los hostnames, **falla cerrado**.
- **Cabeceras de seguridad:** configuradas en [.htaccess](.htaccess) (CSP, HSTS, `X-Frame-Options`, `X-Content-Type-Options`, etc.).
- **Auditoría:** los triggers completan `usr_insert` / `fec_insert` / `usr_update` / `fec_update` / `usr_delete` / `fec_delete` automáticamente. El actor real se propaga con la variable de sesión MariaDB `@app_current_user` (ver [`app/conexion.php`](app/conexion.php)).

---

## Configuración

### Variables de entorno

Copia [`.env.example`](.env.example) a `.env` en la raíz y completa los valores reales:

```bash
cp .env.example .env
```

Variables obligatorias (sin ellas, [`app/conexion.php`](app/conexion.php) aborta con un mensaje genérico):

| Variable | Descripción |
|----------|-------------|
| `DB_HOST` | Host de MariaDB (ej. `127.0.0.1`) |
| `DB_PORT` | Puerto (por defecto `3306`) |
| `DB_NAME` | Nombre de la base de datos (`db_dlgc_rrhh`) |
| `DB_USER` | Usuario de la base de datos |
| `DB_PASSWORD` | Contraseña del usuario |

Variables de correo (multi-proveedor con fallover):

| Variable | Descripción |
|----------|-------------|
| `MAIL_FROM_ADDRESS` / `MAIL_FROM_NAME` | Remitente |
| `BREVO_API_KEY` | Proveedor principal |
| `RESEND_API_KEY` | Respaldo 1 |
| `MAILERSEND_API_KEY` | Respaldo 2 |
| `MAILER_TIMEOUT` | Timeout cURL en segundos (por defecto 15) |

En el servidor, el `.env` debe ser legible por el usuario de Apache:

```bash
chown www-data:www-data .env && chmod 640 .env
```

### Archivos `config/`

Los archivos reales [`config/mail_config.php`](config/mail_config.php), [`config/storage_config.php`](config/storage_config.php) y [`config/turnstile_config.php`](config/turnstile_config.php) están **excluidos del control de versiones** (`.gitignore`). Solo se versionan sus plantillas `.example`:

- [`config/mail_config.php.example`](config/mail_config.php.example)
- [`config/storage_config.php.example`](config/storage_config.php.example)
- [`config/turnstile_config.php.example`](config/turnstile_config.php.example)

---

## Instalación y puesta en marcha

> Los scripts [SETUP_DATABASE.md](scripts/SETUP_DATABASE.md) y [SETUP_RBAC.md](scripts/SETUP_RBAC.md) aún muestran comandos `psql` (PostgreSQL). El motor activo es **MariaDB**: usa los comandos `mariadb` documentados en [migracion_a_mariadb.md](migracion_a_mariadb.md) y los que aparecen a continuación.

```powershell
# 1. Instalar dependencias de Composer
composer install

# 2. Copiar y editar la configuración
Copy-Item .env.example .env          # completar DB_* y llaves de correo

# 3. Crear el esquema (solo si la BD está vacía)
$exe = 'C:\Program Files\MariaDB 13.0\bin\mariadb.exe'
Get-Content -Raw 'scripts\modelo_mariadb.sql' | & $exe -h 127.0.0.1 -P 3306 -u root -p db_dlgc_rrhh
```

### Triggers

```powershell
Get-Content -Raw 'scripts\triggers\auditorias.sql'      | & $exe -h 127.0.0.1 -P 3306 -u root -p db_dlgc_rrhh
Get-Content -Raw 'scripts\triggers\softdelete.sql'      | & $exe -h 127.0.0.1 -P 3306 -u root -p db_dlgc_rrhh
Get-Content -Raw 'scripts\triggers\borrado_fisico.sql'  | & $exe -h 127.0.0.1 -P 3306 -u root -p db_dlgc_rrhh
Get-Content -Raw 'scripts\triggers\sst_convivencia.sql' | & $exe -h 127.0.0.1 -P 3306 -u root -p db_dlgc_rrhh
```

### Funciones almacenadas

```powershell
# Recrea TODAS las fun_*.sql y proc_*.sql de scripts/functions/
.\scripts\rebuild_functions.ps1
# o con contraseña explícita:
.\scripts\rebuild_functions.ps1 -MyPassword "mi_clave"
```

### Seeds

```powershell
$exe = 'C:\Program Files\MariaDB 13.0\bin\mariadb.exe'

# Catálogos geográficos e instituciones
Get-Content -Raw 'scripts\inserts\dpts_municipios.sql'    | & $exe -h 127.0.0.1 -P 3306 -u root -p db_dlgc_rrhh
Get-Content -Raw 'scripts\inserts\institutions_insert.sql'| & $exe -h 127.0.0.1 -P 3306 -u root -p db_dlgc_rrhh

# RBAC (roles, módulos, operaciones, asignaciones, tipos de permiso) — versión MariaDB
Get-Content -Raw 'scripts\inserts\rbac_seeds_mariadb.sql' | & $exe -h 127.0.0.1 -P 3306 -u root -p db_dlgc_rrhh

# Administrador de pruebas con TODOS los permisos (idempotente)
Get-Content -Raw 'scripts\inserts\seed_admin_rbac.sql'    | & $exe -h 127.0.0.1 -P 3306 -u root -p db_dlgc_rrhh

# Festivos nacionales de Colombia (años 2025-2027)
Get-Content -Raw 'scripts\inserts\festivos_seed.sql'      | & $exe -h 127.0.0.1 -P 3306 -u root -p db_dlgc_rrhh
```

### Credenciales de prueba

| Campo | Valor |
|-------|-------|
| Usuario | `admin` |
| Contraseña | `Admin123*` |

> **Cambia la contraseña en producción.** Se genera con `password_hash()` de PHP (el seed ya incluye el hash).

---

## Mapa de módulos

Convención de IDs de operación: `id_modulo * 10 + [1=VER, 2=CREAR, 3=ACTUALIZAR, 4=ELIMINAR, 5=RESTAURAR]`.

| ID | Módulo | Carpeta / plantilla | Notas |
|----|--------|--------------------|-------|
| 1 | Inicio | `templates/firstpage.php` | Dashboard |
| 3 | Solicitudes y Permisos | `templates/solicitud_permiso.php` | |
| 4 | Empleados | `src/empleados/` | CRUD SRC |
| 5 | Comunicados | `templates/comunicados.php` | Público |
| 6 | Roles Operaciones | `src/roles_operaciones/` | |
| 7 | Afiliaciones Empleados | `src/afiliaciones_empleados/` | |
| 8 | Áreas | `src/area/` | |
| 9 | ARL | `src/arl/` | |
| 10 | Bancos | `src/banco/` | |
| 11 | Caja Compensación | `src/cajacompensacion/` | |
| 12 | Cesantías | `src/cesantias/` | |
| 13 | Contratos Empleados | `src/contratos_empleados/` | |
| 14 | EPS | `src/eps/` | |
| 15 | Nómina | `src/nomina/` | |
| 16 | Pensiones | `src/pension/` | |
| 17 | Roles | `src/roles/` | |
| 18 | Módulos | `src/modulos/` | |
| 19 | Operaciones | `src/operaciones/` | |
| 20 | Usuarios | `src/usuarios/` | |
| 21 | Permisos por Usuario | `src/permisos_usuarios/` | |
| 22 | Directorio de Empleados | `templates/empleados.php` + `ficha_tecnica.php` | |
| 23 | Códigos de Registro | `templates/codigos_registro.php` | |
| 24 | Administración de Comunicados | `src/comunicados/` | |
| 25 | SST | `templates/sst.php` | Público |
| 26 | Administración SST | `src/sst/` | |
| 27 | Aprobación RRHH de Permisos | bandeja en `solicitud_permiso.php` | Aprobación de un solo nivel (RRHH) |
| 28 | Días Festivos | `src/dias_festivos/` | Festivos de EMPRESA (los NACIONAL son de solo lectura) |
| 29 | Gestión de Vacaciones | `templates/vacaciones.php` | |
| 30 | Gestor de Archivos | `templates/gestor_archivos.php` | Versiones de archivos y registro inicial de documentos para empleados |
| 31 | Documentación | `templates/documentacion.php` | Transversal: solo VER/CREAR, sin editar/eliminar |

> La aprobación de permisos/vacaciones es de un solo nivel (RRHH, módulo 27). El jefe directo es un dato informativo y no participa en la aprobación.

---

## Guías de operación comunes

### Reconstruir funciones almacenadas

Tras modificar cualquier `fun_*.sql` / `proc_*.sql` (o después de corregir collation), reconstruye todo:

```powershell
.\scripts\rebuild_functions.ps1
```

El script hace `DROP ... IF EXISTS` de todos los objetos detectados y los recrea en orden alfabético. Existe equivalente bash en [`scripts/rebuild_functions.sh`](scripts/rebuild_functions.sh).

### Crear el usuario administrador

Ejecuta el seed idempotente (requiere haber cargado antes `rbac_seeds_mariadb.sql`):

```powershell
Get-Content -Raw 'scripts\inserts\seed_admin_rbac.sql' | & $exe -h 127.0.0.1 -P 3306 -u root -p db_dlgc_rrhh
```

Esto crea/restaura el rol `ADMINISTRADOR`, el usuario `admin` y le asigna **todos** los permisos directos en `t_usuarios_operaciones`.

### Banear o eliminar un usuario

Existen **dos niveles** según lo definitivo que quieras que sea el bloqueo.

#### 1. Baneo lógico (soft delete) — recomendado y reversible

Desde la interfaz, el baneo se hace **por módulo**:

1. **Módulo Usuarios (20):** en `src/usuarios/listar_usuarios.php`, botón *Eliminar* → [`src/usuarios/eliminar_usuarios.php`](src/usuarios/eliminar_usuarios.php) → llama `fun_softdelete_usuarios(id_usuario)`.

   Marca la fila de `t_usuarios` con `fec_delete` y `usr_delete` (no borra nada físicamente).

2. **Módulo Empleados (4):** en `src/empleados/listar_empleados.php`, botón *Eliminar* → [`src/empleados/eliminar_empleados.php`](src/empleados/eliminar_empleados.php) → llama `fun_softdelete_empleados(id_usuario)`.

   Marca la fila correspondiente de `t_empleados`.

Un usuario con sesión activa deja de pasar `auth_guard` cuando sus datos están marcados como eliminados, por lo que **deja de poder entrar**. Al ser lógico, puedes revertirlo en cualquier momento (ver [Restaurar un usuario](#restaurar-un-usuario-baneado)).

#### 2. Baneo físico (permanente) — limpieza total de datos

Para purgar de forma **permanente** a un usuario (por ejemplo, usuarios de prueba en producción), usa [`scripts/delete_usuario_fisico.sql`](scripts/delete_usuario_fisico.sql):

1. Edita la línea `SET @uid = '1234567891';` con el documento (`id_usuario`) del usuario.
2. Ejecuta desde consola:

   ```bash
   mariadb -u TU_USUARIO -p db_dlgc_rrhh < "c:\Apache24\htdocs\dlgc_rrhh\scripts\delete_usuario_fisico.sql"
   ```

   o desde el cliente interactivo:

   ```sql
   source c:/Apache24/htdocs/dlgc_rrhh/scripts/delete_usuario_fisico.sql
   ```

3. **Presta atención al PASO 2b** (referencias como actor secundario): si alguna consulta devuelve `> 0`, significa que ese usuario es jefe/aprobador/encargado de datos de **otras personas**. **Detente** en ese caso: purgarlo destruiría datos ajenos.

Qué hace el script internamente:

- **PASO 1-2:** verifica y contabiliza qué se va a borrar.
- **PASO 3:** limpia tablas satélite sin trigger de soft delete (tokens, intentos, evidencias, etc.).
- **PASO 4:** respalda las filas maestras en `bck_usuarios_pruebas` y `bck_empleados_pruebas`.
- **PASO 5-6:** hace `DROP` temporal de los triggers de soft delete implicados y ejecuta los `DELETE` en orden (hijos antes que padres).
- **PASO 7:** vuelve a crear los triggers **idénticos**.
- **PASO 8:** verifica que queden 0 filas y que los triggers estén restaurados.

Los archivos en disco de documentación quedan huérfanos en `uploads/documentos/<id_documento>/`; bórralos a mano después si aplica.

### Restaurar un usuario baneado

Si el baneo fue **lógico**, se restaura desde la interfaz:

- **Usuarios:** [`src/usuarios/restore_usuarios.php`](src/usuarios/restore_usuarios.php) → `fun_restore_usuarios(id_usuario)`.
- **Empleados:** [`src/empleados/restore_empleados.php`](src/empleados/restore_empleados.php) → `fun_restore_empleados(id_usuario)`.

Si el baneo fue **físico**, solo se puede recuperar desde los respaldos `bck_*_pruebas` si el script los creó antes de borrar.

### Agregar festivos del calendario colombiano

Los festivos **nacionales** se siembran con SQL puro (no desde la interfaz), usando la función `fun_sembrar_festivos_colombia(año)`.

#### Añadir un año nuevo

```sql
-- Requiere las funciones reconstruidas (rebuild_functions.ps1)
SELECT fun_sembrar_festivos_colombia(2028);
```

La función:

- Calcula los **18 festivos civiles** colombianos del año (fijos, basados en Pascua y trasladados por la Ley Emiliani al lunes siguiente).
- Los inserta en `t_dias_festivos` con `tipo_festivo = 'NACIONAL'` y `descuenta_salario = FALSE`.
- Es **idempotente** (`INSERT IGNORE`): ignora fechas que ya existan, por lo que puedes re-ejecutarla sin riesgo de duplicados.
- Valida que el año esté entre 2000 y 2100.

#### Añadir varios años de golpe

El archivo [`scripts/inserts/festivos_seed.sql`](scripts/inserts/festivos_seed.sql) siembra varios años seguidos:

```sql
SELECT fun_sembrar_festivos_colombia(2025);
SELECT fun_sembrar_festivos_colombia(2026);
SELECT fun_sembrar_festivos_colombia(2027);
```

Para sembrar un año nuevo, agrega una línea `SELECT fun_sembrar_festivos_colombia(<año>);` y ejecuta el archivo:

```powershell
Get-Content -Raw 'scripts\inserts\festivos_seed.sql' | & $exe -h 127.0.0.1 -P 3306 -u root -p db_dlgc_rrhh
```

#### Algoritmo de cálculo

El cálculo vive en [`scripts/functions/dias_festivos/proc_calcular_festivos_colombia.sql`](scripts/functions/dias_festivos/proc_calcular_festivos_colombia.sql):

- **Fijos:** Año Nuevo, Día del Trabajo, Independencia (20-jul), Batalla de Boyacá, Inmaculada Concepción, Navidad.
- **Basados en Pascua (sin traslado):** Jueves Santo, Viernes Santo.
- **Ley Emiliani (traslado al lunes siguiente):** Reyes Magos, San José, San Pedro y San Pablo, Asunción, Día de la Raza, Todos los Santos, Independencia de Cartagena.
- **Basados en Pascua + traslado:** Ascensión, Corpus Christi, Sagrado Corazón.

Depende de [`fun_calcular_pascua`](scripts/functions/dias_festivos/fun_calcular_pascua.sql) y [`fun_siguiente_lunes`](scripts/functions/dias_festivos/fun_siguiente_lunes.sql).

#### Verificar

```sql
SELECT COUNT(*) FROM t_dias_festivos WHERE fec_delete IS NULL AND tipo_festivo = 'NACIONAL';
SELECT fecha, descripcion FROM t_dias_festivos WHERE YEAR(fecha) = 2028 ORDER BY fecha;
```

### Administrar festivos de empresa

Los festivos de **empresa** (`tipo_festivo = 'EMPRESA'`) **no** van por seed: se administran desde la aplicación, módulo **Días Festivos (28)** en [`src/dias_festivos/`](src/dias_festivos/).

El endpoint [`app/festivos_listar.php`](app/festivos_listar.php) expone los festivos (nacionales + empresa) en JSON para que el frontend excluya domingos y festivos al contar días hábiles.

### Restaurar una base de datos desde cero

Si reconstruyes la BD con `modelo_mariadb.sql`, recuerda **volver a aplicar**:

1. [`scripts/triggers/*.sql`](scripts/triggers/)
2. [`scripts/inserts/rbac_seeds_mariadb.sql`](scripts/inserts/rbac_seeds_mariadb.sql)
3. [`scripts/inserts/seed_admin_rbac.sql`](scripts/inserts/seed_admin_rbac.sql)

> **Fix rápido para BD existentes:** si el login falla con *"error del servidor"* (error 1267 de collation), aplica [`scripts/inserts/alter_tablas_documentos.sql`](scripts/inserts/alter_tablas_documentos.sql) y luego `rebuild_functions.ps1`.

---

## Convenciones de desarrollo

- Cada módulo en [`src/<dominio>/`](src/) expone: `listar_*`, `forma_*`, `insertar_*`, `editar_*`, `update_*`, `eliminar_*`, `restore_*`.
- **No enviar manualmente** `usr_insert` / `fec_insert` / `usr_update` / `fec_update` / `usr_delete` / `fec_delete` desde PHP: los triggers de auditoría los completan solos.
- **Soft delete** vía `fun_softdelete_*` / `fun_restore_*`. Nunca `DELETE` físico, salvo tablas temporales (tokens, registros pendientes) que ya tengan trigger de borrado físico.
- **Conexión DB:** siempre vía [`app/conexion.php`](app/conexion.php) (`$conexion`, PDO singleton). No abrir conexiones nuevas.
- **Validación de entradas:** usar [`app/helpers/InputSanitizer.php`](app/helpers/InputSanitizer.php) (`digits`, `intValue`, `decimalString`, `date`, `whitelist`, `boundedText`, `letters`, `document`, `telefono`, `email`, `username`) al inicio de cada `insertar_*` / `update_*`, y reflejar `pattern` / `inputmode` / `min` / `maxlength` en los formularios. Los `CHECK` de [`scripts/modelo_mariadb.sql`](scripts/modelo_mariadb.sql) son la última línea de defensa.
- **Nuevo endpoint:** incluir `auth_guard.php` (+ `src_guard.php` si aplica) al inicio y `csrf_validate()` para mutaciones.
- **CSRF masivo:** si faltan tokens, [`scripts/add_csrf_tokens.py`](scripts/add_csrf_tokens.py) los añade automáticamente.

---

## Almacenamiento de archivos

Los módulos **Documentación (31)** y **Gestor de Archivos (30)** guardan archivos en `uploads/documentos/<id_documento>/` con `proveedor='LOCAL'`.

- En la BD solo se persiste la referencia (`storage_key`) + hash SHA-256.
- El `CHECK` de `t_documentos_versiones` admite `LOCAL`, `R2`, `BUNNY` y `CLOUDFLARE_IMAGES`.
- Documentación completa en [modulos_documentacion_gestor_archivos.md](modulos_documentacion_gestor_archivos.md).

---

## Correo multi-proveedor

El envío de correo vive en [`app/mail/`](app/mail/) y usa una cadena de proveedores con **conmutación por fallo automática**:

```
Brevo (principal) → Resend (respaldo 1) → MailerSend (respaldo 2)
```

Solo se usan los proveedores cuya API key esté definida en `.env`. Cada intento tiene timeout configurable (`MAILER_TIMEOUT`) y el fallover queda registrado en `logs/mailer.log`.

---

## Deuda técnica conocida

> **No "arreglar" estos puntos sin que se pidan explícitamente.**

- Varios endpoints insertan/actualizan con campos de auditoría manuales en vez de usar las funciones `fun_*` (p. ej. `app/solicitud_permiso.php`, `app/register.php`, `app/recuperar_contrasena.php`, `app/helpers/RateLimiter.php`).
- Datos simulados/estáticos en [templates/firstpage.php](templates/firstpage.php), [templates/comunicados.php](templates/comunicados.php), [assets/js/empleados.js](assets/js/empleados.js) y [assets/js/solicitud_permiso.js](assets/js/solicitud_permiso.js).
- Módulos incompletos: *"Mis Incapacidades"* (sin plantilla), Comunicados (CRUD backend como función SQL sin conectar), `src/src_empleado/` y `src/src_jefe/` vacíos.
- [`src/usuarios/listar_usuarios.php`](src/usuarios/listar_usuarios.php) expone la columna `contrasena` (hash) en el listado — evitar reproducir este patrón.

Detalle completo en la sección 5 de [REQUIREMENTS.md](REQUIREMENTS.md).

---

## Documentación relacionada

- [REQUIREMENTS.md](REQUIREMENTS.md) — requerimientos funcionales/no funcionales (fuente de verdad generada desde el código).
- [migracion_a_mariadb.md](migracion_a_mariadb.md) — historial de la migración PostgreSQL → MariaDB.
- [modulos_documentacion_gestor_archivos.md](modulos_documentacion_gestor_archivos.md) — módulos Documentación (31) y Gestor de Archivos (30).
- [scripts/SETUP_DATABASE.md](scripts/SETUP_DATABASE.md) y [scripts/SETUP_RBAC.md](scripts/SETUP_RBAC.md) — guías de setup (aún con comandos `psql`; ver la nota de migración).
