# EasyPodcast — Instalador

Instalador automático de un solo archivo para [EasyPodcast](https://github.com/educollado/EasyPodcast). Descarga la última release desde GitHub, la extrae en el servidor y crea la base de datos SQLite desde el navegador.

## Requisitos

| Componente | Mínimo |
|---|---|
| PHP | 8.0+ (compatible con PHP 8.6) |
| Extensiones PHP | `pdo_sqlite`, `sqlite3`, `fileinfo`, `xmlwriter`, `zip`, `gd`, `curl`, `simplexml`, `exif` |
| Directorio de instalación | Escribible por el servidor web, con espacio temporal y enlaces duros disponibles (`link()`) |
| Extracción del paquete | `phar` (PharData) **o** `exec()` habilitado con `tar` disponible |

**Recomendado:** Apache con `mod_rewrite` habilitado para URLs amigables de episodios.

## Instalación con FTP y navegador sin código

1. Abre la [página de instalación de EasyPodcast](https://www.easypodcast.eu/es/#instalar), introduce la dirección HTTPS de tu sitio y descarga un solo archivo, `instalar.php`.
2. Sube ese archivo por FTP a la raíz del sitio, en un directorio vacío y escribible por PHP. Mantén abierta la pestaña desde la que lo descargaste.
3. Vuelve a esa pestaña, pulsa **Abrir el asistente** y sigue los pasos. Abre el panel desde el mismo navegador para elegir el usuario y la contraseña del primer administrador.

La descarga personalizada requiere EasyPodcast 2.4.0 o posterior. El permiso de alta caduca a los 30 minutos. Este método no requiere acceso a la terminal ni configurar un código en PHP.

## Instalación desde la terminal sin código

En la raíz del sitio, descarga un solo archivo y ejecútalo con PHP:

```bash
wget -O instalar.php https://github.com/educollado/EasyPodcast-Installer/releases/latest/download/instalar.php
php instalar.php https://tu-dominio.com
```

Abre el enlace privado que aparece en la terminal y sigue el asistente en el mismo navegador. El enlace caduca a los 30 minutos. Una vez en el panel, elige el usuario y la contraseña del primer administrador.

Si ya instalaste EasyPodcast 2.4.0 o posterior y aún falta crear el primer administrador, estos mismos comandos abren directamente el alta con la base existente.

## Instalación con el archivo genérico

1. Descarga [`instalar.php` de la última release](https://github.com/educollado/EasyPodcast-Installer/releases/latest/download/instalar.php) y súbelo al directorio raíz de tu servidor web donde quieras instalar EasyPodcast (debe estar vacío o ser el único archivo en ese directorio).

2. Abre el instalador en tu navegador:
   ```
   https://tu-dominio.com/instalar.php
   ```

3. Sigue los tres pasos del asistente:
   - **Compatibilidad** — verifica que el servidor cumple todos los requisitos.
   - **Directorio** — comprueba si el directorio está limpio; si hay archivos previos, puedes eliminarlos desde esta pantalla.
   - **Instalación** — descarga y extrae la última release de EasyPodcast desde GitHub y crea la base de datos.

4. Abre el panel de administración desde la pantalla de confirmación. Para crear el primer administrador, configura `PODCAST_SETUP_TOKEN` en el entorno de PHP e introduce el código en el panel. Puedes retirar el valor tras el alta. Consulta la [guía de configuración de EasyPodcast](https://github.com/educollado/EasyPodcast/blob/main/SERVIDORES_WEB.md#alta-inicial-y-proxies-de-confianza).

> **Seguridad:** el instalador intenta borrarse a sí mismo al completarse. Si el aviso indica que no pudo eliminarse, **borra `instalar.php` manualmente** antes de usar la aplicación.

## Qué hace el instalador

1. Consulta la [API de releases de GitHub](https://api.github.com/repos/educollado/EasyPodcast/releases/latest) para obtener la versión más reciente.
2. Descarga el archivo `.tar.gz` de la release y lo prepara en un directorio temporal.
3. Extrae el paquete con `PharData` (preferido) o con `exec(tar)` como método de reserva.
4. Comprueba que `.htaccess` esté instalado y, si el paquete lo omite, lo recupera desde la misma etiqueta de GitHub.
5. Inicializa la base de datos SQLite ejecutando `schema.sql` completo mediante PDO.
6. Instala los archivos y crea los directorios `audios/`, `images/` y `cache/`. Si se confirmó un borrado, lo realiza después de validar el paquete y el esquema.
7. Se autoelimina una vez completada la instalación.

## Estructura generada tras la instalación

```
tu-directorio/
├── .htaccess         # Seguridad y rutas amigables de Apache
├── admin.php          # Panel de administración
├── index.php          # Sitio público del podcast
├── podcast.sqlite     # Base de datos SQLite
├── schema.sql         # Esquema de la base de datos
├── audios/            # Archivos de audio de los episodios
└── images/            # Imágenes de episodios y portada
```

## Solución de problemas

| Problema | Solución |
|---|---|
| Error en la comprobación de extensiones | Activa las extensiones PHP requeridas en `php.ini` o contacta con tu proveedor de hosting |
| El directorio no es escribible | Ajusta los permisos: `chmod 755 /ruta/al/directorio` |
| Falla la extracción del paquete | Verifica que la extensión `phar` esté habilitada o que `exec()` no esté desactivada en `disable_functions` |
| No se puede crear la base de datos | Comprueba que las extensiones `pdo_sqlite` y `sqlite3` estén activas |
| No se pudo descargar el paquete | Verifica que el servidor tenga acceso a Internet y que cURL o `allow_url_fopen` estén habilitados |

## Licencia

Distribuido bajo la licencia [GNU General Public License v3.0](LICENSE).
