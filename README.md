# GDrive Storage para GLPI

Almacena los documentos adjuntos de GLPI en una Unidad compartida de Google Drive mediante una cuenta de servicio.

- Al subir un adjunto, el archivo se copia a Drive en una subcarpeta por año (`<Unidad>/<AAAA>/archivo`) y se elimina del disco local solo si la copia fue exitosa.
- Al descargar o visualizar un documento, se sirve desde Drive sin escribirlo en disco. Opcionalmente se guarda una copia local en caché durante 7 a 15 días.
- Al purgar un documento en GLPI, se elimina también en Drive.
- Antes de desinstalar, "Migrar a local" devuelve los archivos al servidor y verifica su MD5.

Compatibilidad: GLPI 10.0.0 a 12.9.99, PHP 8.1 o superior.

## 1. Instalar dependencias

Dentro del directorio del plugin:

```bash
composer install --no-dev --optimize-autoloader
```

La carpeta `vendor/` debe quedar dentro de `plugins/gdrivestorage/`.

## 2. Crear la cuenta de servicio en Google Cloud

1. En [console.cloud.google.com](https://console.cloud.google.com), crear o elegir un proyecto.
2. Habilitar **Google Drive API** en *APIs y servicios > Biblioteca*.
3. En *IAM y administración > Cuentas de servicio*, crear una cuenta. No necesita roles de proyecto.
4. En la cuenta, *Claves > Agregar clave > Crear clave nueva > JSON*. Guarde el archivo en un lugar seguro.

Si aparece `iam.disableServiceAccountKeyCreation`, un administrador de la organización debe permitir la creación de claves para ese proyecto.

## 3. Dar acceso a la Unidad compartida

1. En Google Drive, crear una **Unidad compartida** para los adjuntos de GLPI.
2. Abrir *Administrar miembros* y agregar el correo de la cuenta de servicio (`...@...iam.gserviceaccount.com`) con el rol **Gestor de contenido**.
3. Si Google muestra "dominio no compatible", el administrador del dominio debe permitir `gserviceaccount.com` para compartir, o configurar delegación de dominio.
4. Copiar el ID de la unidad desde la URL `https://drive.google.com/drive/folders/<ID>`.

## 4. Activar el plugin en GLPI

1. Copiar el directorio `gdrivestorage` a `plugins/` de GLPI.
2. En *Configuración > Plugins*, instalar y activar **GDrive Storage**.
3. Abrir la configuración del plugin:
   - Subir el JSON de la cuenta de servicio o pegar su contenido. Se guarda cifrado con `GLPIKey`.
   - Escribir el ID de la Unidad compartida.
   - Elegir los días de caché local (7 a 15).
4. Pulsar **Probar conexión con Google Drive**. Si falla, el mensaje indica si el problema es de permisos o del ID.
5. Guardar.

El plugin registra una tarea automática `gdrivestorage_cache_cleanup` que elimina las copias locales vencidas. Verifíquela en *Configuración > Acciones automáticas*.

## 5. Redirigir las descargas de GLPI

Las descargas nativas usan `front/document.send.php?docid=X`. Para que pasen por el plugin hay que redirigir esa ruta a `plugins/gdrivestorage/front/download.php`, conservando el parámetro `docid`.

Si el documento no está en Drive, el endpoint sirve el archivo local, por lo que el comportamiento es el mismo.

### Apache

En la configuración del VirtualHost de GLPI, dentro de `<Directory>` o en el `.htaccess` de la raíz:

```apache
RewriteEngine On
RewriteCond %{QUERY_STRING} (^|&)docid=\d+
RewriteRule ^front/document\.send\.php$ /plugins/gdrivestorage/front/download.php [QSA,L]
```

### Nginx

```nginx
location = /front/document.send.php {
    set $gds_script $document_root/front/document.send.php;
    if ($args ~* "(^|&)docid=[0-9]+") {
        set $gds_script $document_root/plugins/gdrivestorage/front/download.php;
    }
    fastcgi_pass php-fpm;
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $gds_script;
}
```

Ajuste `php-fpm` al nombre de su upstream. Nginx no está instalado en el contenedor actual; esta sección queda como referencia.

> En GLPI 12 el DocumentRoot es `public/`. Verifique que `/plugins/...` sea accesible por la web; si no, agregue un alias hacia el directorio de plugins.

## 6. Desinstalar

1. Abrir la configuración del plugin y pulsar **Migrar a local y preparar desinstalación**.
2. Revisar el informe. Si hay fallos, corríjalos y repita la migración.
3. Desinstalar el plugin. La desinstalación se bloquea mientras haya documentos en Drive.

Las copias en Google Drive no se eliminan al migrar. Bórrelas manualmente si ya no las necesita.

## Registros

Los errores se escriben en `files/_log/gdrivestorage.log`.

## Seguridad

- El JSON de la cuenta de servicio es un secreto. No lo comparta por chat ni correo.
- Solo usuarios con permiso `config` UPDATE pueden ver y cambiar la configuración.
- Rote la clave de la cuenta de servicio periódicamente.
