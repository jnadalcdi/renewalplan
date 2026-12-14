# Renewal Plan — plugin de GLPI para la renovación de equipos

**Renewal Plan** es un plugin para [GLPI](https://glpi-project.org/) 11 que ayuda a planificar la renovación del parque de ordenadores. Calcula cuándo toca sustituir cada equipo a partir de su **fecha de compra** y del **periodo de renovación** de su área de uso, y muestra un panel con los equipos caducados, los que caducan pronto y los que están al día.

## Qué hace

- **Áreas de uso** (oficina, oficina técnica, producción…), cada una con su periodo de renovación en años.
- **Excepciones por tipo de ordenador**: un tipo concreto dentro de un área puede tener otro periodo (por ejemplo, portátiles de producción cada 3 años en vez de 5).
- **Asignación de área** desde la pestaña *Renovación* de cada ordenador o, en bloque, con la acción masiva *Asignar área de uso* del listado de ordenadores.
- **Panel *Activos > Plan de renovación*** con cada equipo clasificado por colores:
  - 🔴 **Caducado**: ya ha superado su fecha de renovación.
  - 🟠 **Caduca pronto**: dentro del margen de aviso (12 meses por defecto).
  - 🟢 **Al día**.
  - ⚪ **Faltan datos**: sin fecha de compra o sin área asignada.
  Incluye filtros (varias áreas y tipos a la vez) y una matriz de equipos por área y tipo para ver de un vistazo dónde se concentran las sustituciones.
- **Pestaña *Resúmenes***: la matriz por área y tipo, el **parque por tipo de ordenador** y el **parque por área de uso**: cuántos equipos hay en cada línea, cuántos están caducados, cuántos caducan pronto y cuántos están marcados para renovar, con su porcentaje. Se pueden marcar varias líneas (por ejemplo, torres y portátiles) para ver su suma.
- **Edición directa en la tabla** del área de uso, tipo, ubicación, usuario y fecha de compra. La tabla se abre en modo lectura; el botón *Editar tabla* activa la edición. Cada cambio se guarda al momento y la fila recalcula su fecha de renovación y su color.
- **Marca "Renovar"** (en modo edición): una casilla por equipo para elegir cuáles se van a renovar (por ejemplo, de entre los caducados), con filtro "Solo a renovar" para verlos, imprimirlos o exportarlos, y un botón para quitar todas las marcas al terminar. Los marcados se resaltan en **amarillo fosforito** en la lista, en los resúmenes (columna "A renovar" y número amarillo en la matriz) y en los PDF.
- **Filtros guardados**, comunes para todos los usuarios: se guardan los filtros y el orden actuales con un nombre (por ejemplo, "CPD torres y portátiles") y se aplican con un clic desde un botón. Cualquiera puede crearlos; solo quien lo creó o un administrador puede actualizarlos, renombrarlos o eliminarlos. Cada usuario puede elegir uno para que se le abra por defecto.
- **Orden por varias columnas**: en el formulario de filtros, "Ordenar por" y "Luego por" (hasta tres niveles, ascendente o descendente). También con clic en las cabeceras (Mayús + clic añade un nivel).
- **Exportación** de la lista filtrada a CSV (Excel), con las columnas que cada usuario elija y guarde (*Columnas de informes*).
- **Imprimir (PDF)**, desde el botón de arriba, según la pestaña abierta: en *Lista*, la lista con sus filtros y orden (si es un filtro guardado, el título es su nombre, que también va en el nombre del fichero); en *Resúmenes*, los recuadros que marques (matriz por área y tipo, parque por tipo, parque por área, con las líneas marcadas) juntos en un mismo PDF. Papel A4 o A3, vertical o apaisado.
- **Informes guardados** (compartidos por todos los usuarios): un configurador para guardar con un nombre un filtro guardado (o todos los equipos), las columnas y el papel, e imprimirlo en PDF o exportarlo a CSV con un clic. El informe sigue al filtro: si se actualiza el filtro guardado, el informe cambia; su nombre es el título del PDF. Lo cambia o borra quien lo creó o quien puede configurar GLPI.
- **Configuración** (*Configuración > General > Plan de renovación*): meses de aviso y estados de GLPI que se excluyen del plan (por ejemplo, equipos dados de baja).

La fecha de compra se toma de la **información financiera** de GLPI, por lo que para ver el panel hacen falta permisos de lectura sobre *Ordenadores* y sobre *Información financiera*. Para modificar la configuración hace falta permiso de actualización sobre *Configuración*.

## Requisitos

- GLPI **11.0.x**
- PHP 8.2 o superior (el que exija tu versión de GLPI)

## Instalación

1. Copia el plugin en la carpeta `plugins/renewalplan` de GLPI:

   ```bash
   cd /var/www/html/glpi/plugins
   git clone https://github.com/jnadalcdi/renewalplan.git renewalplan
   ```

2. En GLPI, ve a *Configuración > Plugins*, instala y activa **Renewal Plan**. O por consola:

   ```bash
   php bin/console plugin:install --username=glpi renewalplan
   php bin/console plugin:activate renewalplan
   ```

3. Define las áreas de uso y sus periodos desde el icono de la llave inglesa del plugin.

También se incluye `deploy.sh`, que copia el plugin a un servidor por SSH/rsync, ajusta permisos y limpia la caché (`./deploy.sh --help` para ver opciones).

## Idiomas

Interfaz en inglés y español (`locales/es_ES.po`).

## Desarrollo

El `Makefile` reutiliza el `PluginsMakefile.mk` de GLPI, así que el plugin debe estar dentro de la carpeta `plugins/` de una instalación de GLPI de desarrollo para ejecutar las herramientas (PHPUnit, PHPStan, PHP-CS-Fixer…).

Pautas de desarrollo de plugins de GLPI: <https://glpi-developer-documentation.readthedocs.io/en/latest/plugins/index.html>

## Licencia

[MIT](LICENSE) © Javier Nadal
