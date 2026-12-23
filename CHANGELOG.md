# Changelog

Todos los cambios relevantes del plugin GDrive Storage para GLPI.

## [2.0.3] - 2026-12-23

### Seguridad

- Las descargas se verifican con la suma SHA-1 de GLPI antes de entregarse. Un archivo modificado en Google Drive, incompleto, o un error de Google ya no se entrega como si fuera el documento.
- El tipo de archivo se limpia igual que en GLPI: un valor mal formado ya no puede abrirse como página web.

### Corregido

- Si falla la eliminación en Google Drive de un documento purgado o reemplazado, la tarea automática la reintenta. La configuración muestra las pendientes. Al actualizar se incluyen las que hubieran quedado de versiones anteriores.
- «Migrar a local» ya no falla por documentos que no existen en GLPI, lo que impedía desinstalar.
- El archivo local solo se borra después de comprobar que Google Drive tiene el mismo contenido.
- Una descarga dañada o interrumpida ya no queda en la caché local, y las que hubiera se eliminan al vencer.

### Cambiado

- La descarga empieza cuando el servidor ya recibió el archivo completo de Google Drive.
- La actualización crea la tabla `glpi_plugin_gdrivestorage_deletions`.

## [2.0.2] - 2026-12-23

### Corregido

- La conexión con Google fallaba con «El estado OAuth no es válido o expiró» cuando `session.cookie_samesite` es `Strict`, como en la imagen oficial de GLPI. El URI de redirección no cambia.
- Con la cuenta ya conectada por OAuth, el selector de carpeta, la prueba y todas las operaciones con Drive fallaban por una llamada a un método que no existe en la biblioteca de Google.

### Seguridad

- Los mensajes de error que vienen de Google se escapan antes de mostrarse, y solo se muestran si el `state` es válido.

## [2.0.1] - 2026-12-23

### Corregido

- `rewrite.js` y `config.js` pasan a `public/js/`: GLPI 12 solo sirve archivos estáticos desde `public/`, y devolvía 404.
- Al reemplazar el archivo de un documento se sube la versión nueva y se elimina la anterior de Drive. «Migrar a local» y la limpieza de caché ya no pueden sobrescribir ni borrar el archivo nuevo.
- Instalar o actualizar ya no vuelve a cifrar los secretos guardados.
- La desinstalación se detiene de verdad mientras queden documentos en Drive.
- Los correos incluyen los adjuntos e imágenes que solo están en Drive: se recuperan al encolar el correo.
- Los visitantes sin sesión pueden ver los archivos de la FAQ pública.

### Seguridad

- Los SVG se descargan siempre en lugar de abrirse en el navegador.

### Cambiado

- El archivo local se conserva alrededor de una hora tras subirlo, y mientras lo necesite un correo en cola. Lo elimina la tarea automática, que en instalaciones nuevas se ejecuta cada hora.
- `guzzlehttp/*` se fija a las versiones mayores que usa GLPI 12.

## [2.0.0] - 2026-12-23

### Añadido

- Configuración completa desde la interfaz de GLPI mediante asistente de 5 pasos (requisitos, modo de autenticación, credenciales, conexión, carpeta y prueba final).
- Modo **OAuth para cuentas de Google Workspace** con alcance `drive.file` y `userinfo.email`, flujo de autorización con `state` de un solo uso, refresh token cifrado y revocación al desconectar.
- Selección de carpeta mediante **Google Picker** con API key y token de corta duración servidos por endpoints autenticados (`front/picker.token.php` y `front/picker.save.php`).
- Arquitectura de autenticación desacoplada (`AuthenticatorInterface`, `OAuthAuthenticator`, `ServiceAccountAuthenticator`, `AuthenticatorFactory`).
- Endpoints `front/oauth.authorize.php` y `front/oauth.callback.php` para el flujo OAuth.
- Prueba de conexión real: verifica la carpeta y sube y elimina un archivo temporal en Google Drive.
- Opciones configurables: eliminación del archivo local, límite de tamaño por archivo, tamaño de bloque, días de caché local (0 a 15, por defecto 0) y nivel de log.
- Streaming directo desde Google Drive sin escritura en disco por defecto (`cache_days = 0`).
- Reescritura automática de enlaces `document.send.php?docid=...` a `front/download.php` mediante hook `add_javascript` y `js/rewrite.js`.
- `front/download.php` aplica `Document::canViewFile($_GET)` (permisos nativos, incluido acceso anónimo permitido por GLPI) y usa las excepciones HTTP de GLPI 12.
- Secretos cifrados con `GLPIKey` mediante el hook `secured_configs` de GLPI 12, con respaldo de cifrado manual y marcas de cifrado. Los secretos nunca se muestran de vuelta y un campo vacío conserva el valor guardado.
- Validación de origen/CSRF compatible con GLPI 12 en todas las acciones POST.
- Paquete distribuible con `vendor/` mediante `scripts/build-zip.sh`, `scripts/build-zip.ps1` y `scripts/build-zip.php`.
- `CHANGELOG.md` y `LICENSE` (GPL-2.0-or-later).
- Documentación completa de instalación, configuración de Google Cloud, asistente, opciones, seguridad y diagnóstico.

### Cambiado

- Compatibilidad acotada a GLPI 12 (`PLUGIN_GDRIVESTORAGE_MIN_GLPI = 12.0.0`, `MAX_GLPI = 12.0.99`) y PHP 8.1+.
- Migración automática de instalaciones 1.x de cuenta de servicio al nuevo esquema de configuración (mantiene credenciales y carpeta; caché local pasa a 0 días por defecto).
- La descarga atiende la caché solo si no ha vencido y sirve el archivo local cuando corresponde.
- La desinstalación revoca el token OAuth y bloquea mientras queden documentos mapeados.

### Corregido

- Uso de excepciones `Glpi\Exception\Http\*` en lugar de métodos eliminados en GLPI 12.
- Uso de `Html::redirect` fuera de bloques `try/catch` para no interceptar `RedirectException`.
- `ConfigController` separa los endpoints del Picker y valida la carpeta antes de guardarla.

## [1.0.0] - 2026

### Añadido

- Versión inicial: almacenamiento de documentos de GLPI en Google Drive mediante cuenta de servicio.
- Subida reanudable por bloques, carpetas por año, eliminación del archivo local tras subida correcta y rollback si falla.
- Descarga con comprobación de permisos nativos, caché local opcional (7 a 15 días) y tarea automática de limpieza.
- Migración a local con verificación MD5 y bloqueo de desinstalación con documentos pendientes.
- Configuración en Twig con JSON de cuenta de servicio cifrado con `GLPIKey`.
