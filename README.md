# GDrive Storage para GLPI 12

Almacena los documentos adjuntos de GLPI en Google Drive y los sirve bajo demanda, sin conservar copias locales de forma permanente.

La configuración se realiza íntegramente desde la interfaz de GLPI mediante un asistente de 5 pasos. Se admiten dos modos de autenticación:

- **Google Workspace con OAuth (recomendado)**: una cuenta de Google Workspace se conecta mediante OAuth 2.0 con el alcance `drive.file` y se elige la carpeta de destino con **Google Picker**. La aplicación OAuth debe ser de tipo **Interna** en Google Cloud.
- **Cuenta de servicio (alternativa)**: se sube la clave JSON de una cuenta de servicio y se indica el ID de una carpeta o Unidad compartida a la que se le haya dado acceso.

Los secretos (Client secret, API key, refresh token y JSON de la cuenta de servicio) se almacenan cifrados con `GLPIKey` y nunca se devuelven a la interfaz.

## Funcionamiento

- Al subir un adjunto a GLPI, el archivo se envía a la carpeta configurada dentro de una subcarpeta por año (`<carpeta>/<AAAA>/archivo`).
- Si la subida es correcta y la opción `Eliminar el archivo local` está activa (por defecto), la tarea automática borra el archivo local alrededor de una hora después (o cuando se hayan enviado los correos en cola que lo adjuntan). Si la subida falla, el archivo permanece en el servidor de GLPI.
- Al descargar o previsualizar un documento, se trae de Google Drive a un archivo temporal, se compara con la suma SHA-1 que guarda GLPI y solo se entrega si coincide. No se conserva copia en el servidor (`cache_days = 0` por defecto). Opcionalmente se puede activar una caché local de 1 a 15 días.
- Antes de borrar un archivo local se comprueba que la copia de Google Drive exista y tenga el mismo contenido. Si no, el archivo local se conserva.
- Al purgar un documento en GLPI, se elimina también en Google Drive. Si Google falla, la tarea automática lo reintenta y la configuración muestra cuántos quedan pendientes.
- Antes de desinstalar el plugin, la opción **Migrar a local** descarga los documentos al servidor, verifica su contenido y elimina el mapeo. La desinstalación se bloquea mientras queden documentos mapeados.
- Los enlaces de descarga nativos (`front/document.send.php?docid=X`) se reescriben automáticamente en el navegador hacia `plugins/gdrivestorage/front/download.php?docid=X` mediante el hook `add_javascript`. El endpoint del plugin aplica los permisos nativos de GLPI (`Document::canViewFile($_GET)`).

## Compatibilidad y requisitos

- GLPI **12.0.0 a 12.0.99**
- PHP **8.1 o superior**
- Extensiones PHP: `curl`, `openssl`, `json`, `mbstring`, `fileinfo` (y `zip` solo para construir el paquete)
- Dependencia `google/apiclient` (^2.15) presente en `vendor/`
- URL base de GLPI con HTTPS (necesaria para el flujo OAuth y para el origen del Picker)

El paso 1 del asistente comprueba estos requisitos.

## Instalación

### Desde el ZIP distribuible

El ZIP ya incluye `vendor/`. Descomprímalo dentro del directorio `plugins/` de GLPI de forma que quede `plugins/gdrivestorage/` y después instale y active el plugin en **Configuración > Plugins**.

### Desde el repositorio

Dentro del directorio del plugin:

```bash
composer install --no-dev --optimize-autoloader
```

Copie o monte el directorio como `plugins/gdrivestorage/` e instale/active el plugin en GLPI.

## Configurar la URL base de GLPI

En **Configuración > General**, establezca la *URL de la aplicación* con el dominio HTTPS definitivo, por ejemplo:

```text
https://glpi.ejemplo.com
```

Si GLPI está en un subdirectorio, incluya la ruta (`https://ejemplo.com/glpi`). El plugin construye el URI de redirección OAuth a partir de esta URL:

```text
https://glpi.ejemplo.com/plugins/gdrivestorage/front/oauth.callback.php
```

## Configuración en Google Cloud (modo OAuth)

1. Cree o seleccione un proyecto en [Google Cloud Console](https://console.cloud.google.com) dentro de la organización de Google Workspace.
2. En **APIs y servicios > Biblioteca**, habilite:
   - **Google Drive API**
   - **Google Picker API**
3. En **Google Auth Platform** (o *Pantalla de consentimiento OAuth*):
   - Tipo de usuario: **Interno** (solo cuentas de la organización).
   - Nombre de la aplicación, correo de soporte y correo del desarrollador.
   - En *Acceso a datos* / *Scopes*, añada `https://www.googleapis.com/auth/drive.file` y `https://www.googleapis.com/auth/userinfo.email` si la consola lo solicita.
4. Cree un **ID de cliente OAuth** de tipo **Aplicación web**:
   - URI de redirección autorizado: el que muestra el paso 3 del asistente (exactamente, sin barra final adicional).
5. Cree una **API key** y restrínjala:
   - Restricción de API: **Google Picker API**.
   - Restricción de aplicación: orígenes HTTP(S) de su GLPI, por ejemplo `https://glpi.ejemplo.com/*`.
6. Si la política de Workspace lo exige, en la **Consola de administración de Google Workspace** permita/confíe en el ID de cliente OAuth de la aplicación (**Seguridad > Control de acceso a las apps > Apps de Google** o *API controls*).

Anote el **Client ID**, el **Client secret**, la **API key** y el **número de proyecto** de Google Cloud (se usa como `appId` del Picker).

## Asistente de configuración en GLPI

Abra **Configuración > Plugins > GDrive Storage > Configurar** (solo usuarios con permiso `config` UPDATE).

1. **Requisitos**: comprueba versión de GLPI/PHP, `vendor/`, extensiones, HTTPS, `GLPIKey` y directorio de documentos. Corrija lo que aparezca en rojo y recargue.
2. **Autenticación**: elija **OAuth (cuenta de Google Workspace)** o **Cuenta de servicio**.
3. **Credenciales**:
   - *OAuth*: Client ID, Client secret, API key de Picker y número de proyecto. El URI de redirección se muestra para copiarlo. Los secretos ya guardados aparecen como «Guardado»; dejar el campo vacío conserva el valor actual.
   - *Cuenta de servicio*: suba el JSON o pegue su contenido. El correo de la cuenta de servicio se muestra para compartir la carpeta.
4. **Conexión**:
   - *OAuth*: pulse **Conectar con Google**, autorice con la cuenta de Workspace y vuelva a GLPI. Se muestra el correo conectado y se puede probar la credencial, reconectar o desconectar (revoca el token en Google).
   - *Cuenta de servicio*: pulse **Probar autenticación** para validar la clave.
5. **Carpeta y prueba**:
   - *OAuth*: pulse **Elegir carpeta con Google Picker** y seleccione la carpeta (o Unidad compartida) de destino. El plugin verifica que sea una carpeta con permiso de escritura y guarda su ID.
   - *Cuenta de servicio*: indique el ID de la carpeta/Unidad compartida y un nombre descriptivo opcional.
   - Pulse **Probar conexión y activar**: se verifica la carpeta y se sube y borra un archivo temporal de prueba. Si todo va bien, el plugin queda activo.

### Opciones configurables

- **Eliminar el archivo local tras subir**: activado por defecto.
- **Límite de tamaño por archivo para Drive (MB)**: `0` usa el límite de documentos de GLPI; los archivos que lo superen se conservan solo en local. Valor máximo 2048 MB.
- **Tamaño de bloque de subida (MB)**: 1 a 32, por defecto 8.
- **Días de caché local para descargas**: 0 a 15, por defecto **0** (sin conservar copia en el servidor).
- **Nivel de log**: `error`, `info` (por defecto) o `debug`.

## Modo cuenta de servicio (alternativa)

1. En Google Cloud, cree una cuenta de servicio y descargue su clave JSON (**Claves > Agregar clave > Crear clave nueva > JSON**). Habilite **Google Drive API**.
2. En Google Drive, cree una carpeta o Unidad compartida y comparta con el correo de la cuenta de servicio (`...@...iam.gserviceaccount.com`) como **Gestor de contenido**.
3. En el asistente, elija *Cuenta de servicio*, suba el JSON, copie el ID de la carpeta (último segmento de `drive.google.com/drive/folders/<ID>`) y ejecute la prueba final.

Si aparece `iam.disableServiceAccountKeyCreation`, un administrador de la organización debe permitir la creación de claves para ese proyecto.

## Descargas y reescritura de enlaces

GLPI genera enlaces nativos del tipo `front/document.send.php?docid=X&...`. Como el archivo local se elimina tras subirlo a Drive, el plugin registra `public/js/rewrite.js` mediante `add_javascript` para reescribir esos enlaces (atributos `href`, `src`, `srcset`, `poster`, clics y `window.open`) hacia:

```text
/plugins/gdrivestorage/front/download.php?docid=X&...
```

Se conservan todos los parámetros de la URL original (`docid`, `itemtype`, `items_id`, etc.). El endpoint `front/download.php`:

- localiza el documento y aplica `Document::canViewFile($_GET)`, incluyendo accesos anónimos permitidos por GLPI (por ejemplo FAQ pública);
- sirve el archivo local si existe y su contenido es el registrado en GLPI;
- si no, lo descarga de Google Drive, verifica su contenido y lo entrega; opcionalmente guarda la caché local según `cache_days`.

La descarga empieza cuando el servidor ya tiene el archivo completo, así que los archivos grandes tardan un poco en empezar y necesitan espacio temporal en `files/_tmp`.

Los enlaces ajenos a las páginas de GLPI (por ejemplo, un enlace antiguo enviado por correo) no pasan por el JavaScript; en esos casos conviene usar el enlace del plugin o mantener un proxy/reescritura en el servidor web si se necesita.

## Tareas automáticas y registros

- Tarea automática `gdrivestorage_cache_cleanup` (cada hora): elimina las copias locales de los archivos ya subidos y la caché vencida, y reintenta las eliminaciones pendientes en Google Drive. Si actualiza desde 2.0.0 conserva su frecuencia diaria; puede cambiarla. Visible en **Configuración > Acciones automáticas**.
- Registro: `files/_log/gdrivestorage.log` dentro del directorio de datos de GLPI (en contenedores, normalmente `/var/www/glpi/files/_log/gdrivestorage.log`).

## Seguridad

- Solo administradores con permiso `config` UPDATE pueden ver y cambiar la configuración; los endpoints AJAX del Picker validan sesión, permiso y origen.
- Todas las acciones de configuración usan POST y validan origen/CSRF (en GLPI 12 la protección CSRF nativa es sin tokens; el plugin además comprueba `Origin`/`Referer`/`Sec-Fetch-Site`).
- El flujo OAuth usa `state` aleatorio de un solo uso con caducidad de 15 minutos, asociado al usuario de la sesión. Funciona con `session.cookie_samesite = Strict`: `front/oauth.callback.php` recibe la respuesta de Google sin usar la sesión y la reenvía a `front/oauth.finish.php`, que la valida.
- Los secretos se cifran con `GLPIKey` (hook `secured_configs` de GLPI 12, con respaldo de cifrado manual) y no se muestran nunca de vuelta. Un campo vacío no sobrescribe el secreto guardado.
- El alcance OAuth es `drive.file`, por lo que la aplicación solo accede a los archivos que crea y a la carpeta seleccionada mediante Google Picker.
- Un archivo modificado o dañado en Google Drive no se entrega: el usuario ve un aviso y el error queda en el registro.
- No se crean perfiles ni permisos nuevos en GLPI.

## Migración y desinstalación

1. En **Mantenimiento y desinstalación**, pulse **Migrar a local**. Se descargan todos los documentos mapeados, se verifica su contenido y se elimina el mapeo.
2. Revise el informe; si hay fallos, corríjalos y repita.
3. Desinstale el plugin desde **Configuración > Plugins**. La desinstalación se bloquea si aún hay documentos en Drive, intenta por última vez las eliminaciones pendientes en Drive (las que fallen quedan en el registro), revoca el token OAuth si existe y elimina las tablas y la configuración del plugin.

Las copias en Google Drive no se borran durante la migración; elimínelas manualmente si ya no las necesita. **Reiniciar configuración** en el asistente borra las credenciales y el estado del asistente (y revoca OAuth), pero no elimina archivos de Drive ni el mapeo de documentos.

## Construir el ZIP distribuible

El ZIP debe incluir `vendor/`. Con `vendor/` ya instalado:

```bash
# En Linux/macOS o en el servidor (requiere zip o php)
bash scripts/build-zip.sh

# En Windows
powershell -ExecutionPolicy Bypass -File scripts\build-zip.ps1
```

Si el servidor no tiene `zip` ni `composer` en el host, puede ejecutar el script PHP dentro del contenedor de GLPI (si la extensión `zip` está disponible), por ejemplo:

```bash
podman exec systemd-glpi-web php /var/www/glpi/plugins/gdrivestorage/scripts/build-zip.php
```

El resultado se guarda en `dist/gdrivestorage-<versión>.zip` con la carpeta raíz `gdrivestorage/`.

## Solución de problemas

- **`redirect_uri_mismatch`**: el URI del paso 3 debe coincidir carácter a carácter con el registrado en el cliente OAuth; revise esquema, dominio, ruta y que no sobre una barra final.
- **`access_denied` o «app no verificada/bloqueada»**: confirme que el tipo de consentimiento es **Interno**, que la cuenta pertenece a la organización y que la consola de administración de Workspace permite el ID de cliente.
- **`invalid_grant`**: la autorización fue revocada o caducó; pulse **Volver a autorizar** y luego **Probar conexión y activar**.
- **403 / `insufficientPermissions` en la carpeta**: la cuenta no tiene permiso de escritura en la carpeta elegida. En OAuth vuelva a elegirla con el Picker; en cuenta de servicio comparta la carpeta con la cuenta de servicio como Gestor de contenido.
- **No se abre Google Picker**: verifique que la API de Picker está habilitada, que la API key no está restringida a otra API u otro origen, que el número de proyecto es correcto y que el navegador no bloquea ventanas/scripts de Google.
- **`storageQuotaExceeded`**: la cuota de la cuenta de Google está agotada.
- **La copia de este documento en Google Drive fue modificada o está dañada**: alguien cambió el archivo en Drive. Restaure la versión original desde el historial de versiones de Google Drive.
- **El documento no está disponible temporalmente**: revise `files/_log/gdrivestorage.log`; puede ser un problema de red, credenciales revocadas o permisos sobre la carpeta.

## Licencia

GPL-2.0-or-later. Consulte [LICENSE](LICENSE) y [CHANGELOG.md](CHANGELOG.md).
