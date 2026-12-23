# Changelog

## Siguiente release

- La guía presenta primero la instalación con un solo archivo, FTP y navegador, sin código.

## 1.4.0

- Quien descarga el único archivo `instalar.php` con `wget` puede ejecutarlo con PHP para abrir un enlace privado y crear el primer administrador sin introducir un código.
- El enlace también permite completar un alta pendiente en EasyPodcast 2.4.0 o posterior sin volver a instalar la aplicación.

## 1.3.0

- La página de descarga prepara un instalador que autoriza el alta del primer administrador en el navegador, sin mostrar ni pedir un código.

## 1.2.0

- El instalador conserva la confirmación de borrado, protege las bases `podcast.sqlite` existentes y valida la descarga y el esquema SQLite antes de borrar archivos.
- El esquema se carga completo, incluidas las dos reglas que actualizan los totales de descargas.
- La pantalla final enlaza al panel desde el directorio de instalación y explica cómo configurar el código del primer administrador.
