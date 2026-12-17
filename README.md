# Renewal Plan — plugin de GLPI para la renovación de equipos

**Renewal Plan** es un plugin para [GLPI](https://glpi-project.org/) 11 que ayuda a planificar la renovación del parque de ordenadores y de las licencias de software. Calcula cuándo toca sustituir cada equipo a partir de su **fecha de compra** y del **periodo de renovación** de su área de uso, y muestra un panel con los equipos caducados, los que caducan pronto y los que están al día.

## Qué hace

- **Áreas de uso** (oficina, oficina técnica, producción…), cada una con su periodo de renovación en años.
- **Excepciones por tipo de ordenador**: un tipo concreto dentro de un área puede tener otro periodo (por ejemplo, portátiles de producción cada 3 años en vez de 5).
- **Asignación de área** desde la pestaña *Renovación* de cada ordenador o, en bloque, con la acción masiva *Asignar área de uso* del listado de ordenadores.
- **Panel *Activos > Plan de renovación de ordenadores*** con cada equipo clasificado por colores:
  - 🔴 **Caducado**: ya ha superado su fecha de renovación.
  - 🟠 **Caduca pronto**: dentro del margen de aviso (12 meses por defecto).
  - 🟢 **Al día**.
  - ⚪ **Faltan datos**: sin fecha de compra o sin área asignada.
  Incluye filtros (varias áreas, tipos y estados a la vez, y sistema operativo que contiene o no contiene un texto, por ejemplo "no contiene windows 11", y antigüedad en años o sin fecha de compra) y una matriz de equipos por área y tipo para ver de un vistazo dónde se concentran las sustituciones.
- **Pestaña *Resúmenes***: la matriz por área y tipo, el **parque por tipo de ordenador** y el **parque por área de uso**: cuántos equipos hay en cada línea, cuántos están caducados, cuántos caducan pronto y cuántos están marcados para renovar, con su porcentaje. Además, el **parque por antigüedad**: por cada tipo de ordenador y, debajo, por cada área de uso (con su periodo de renovación; sin contar los equipos sin área), cuántos equipos tienen 0, 1, 2… 9 y 10 o más años, en rojo las edades que ya alcanzan el periodo de renovación y en naranja las que lo alcanzan el año siguiente, con cuántos tienen edad de renovar, su porcentaje y cuántos están marcados. Se pueden marcar varias líneas (por ejemplo, torres y portátiles) para ver su suma; y las líneas marcadas en un recuadro filtran el otro (al marcar torres y portátiles, el parque por área cuenta solo torres y portátiles), y el parque por antigüedad muestra solo los tipos y áreas marcados, con sus sumas recalculadas (y, con el interruptor "Solo marcados para renovar", solo los equipos con la marca "Renovar"), en pantalla y en los PDF de resúmenes. Al pulsar cualquier número de los resúmenes se abre, en otra ventana, la lista filtrada por esa línea y columna (estado, marcados para renovar o antigüedad), para ver el detalle.
- **Edición directa en la tabla** del área de uso, tipo, ubicación, usuario y fecha de compra. La tabla se abre en modo lectura; el botón *Editar tabla* activa la edición. Cada cambio se guarda al momento y la fila recalcula su fecha de renovación y su color.
- **Columnas de la lista** a elegir por cada usuario (botón *Columnas* de la lista): estado, estado del equipo, área, periodo de renovación, tipo, fabricante, modelo, sistema operativo, ubicación, usuario, número de serie, número de inventario, fecha de compra, antigüedad, fecha de renovación y restante; *Renovar* y *Nombre* siempre se muestran.
- **Marca "Renovar"** (en modo edición): una casilla por equipo para elegir cuáles se van a renovar (por ejemplo, de entre los caducados) (si se cambia la fecha de compra y el equipo queda en plazo, la marca se quita sola), con el filtro "Renovar" (todos, marcados o no marcados) para verlos, imprimirlos o exportarlos, y un botón para quitar todas las marcas al terminar. Los marcados se resaltan en **amarillo fosforito** en la lista, en los resúmenes (columna "A renovar" y número amarillo en la matriz) y en los PDF de los informes.
- **Filtros guardados**, comunes para todos los usuarios: se guardan los filtros y el orden actuales con un nombre (por ejemplo, "CPD torres y portátiles") y se aplican con un clic desde un botón. Cualquiera puede crearlos; solo quien lo creó o un administrador puede actualizarlos, renombrarlos o eliminarlos. Cada usuario puede elegir uno para que se le abra por defecto.
- **Orden por varias columnas**: en el formulario de filtros, "Ordenar por" y "Luego por" (hasta tres niveles, ascendente o descendente). También con clic en las cabeceras (Mayús + clic añade un nivel).
- **Informes guardados**: la única forma de imprimir en PDF o exportar a CSV (Excel). El menú muestra los informes de la pestaña abierta. El superadministrador (derecho de configuración de GLPI) los crea en una ventana de configuración: en *Lista*, un filtro guardado (o todos los equipos), las columnas, el papel y, si se quiere, **separar la lista en bloques** por área de uso, tipo, ubicación, usuario, estado de renovación, estado del equipo, año de renovación o marca "Renovar" (cada bloque con su título, su número de equipos y su tabla); en *Resúmenes*, los recuadros (matriz por área y tipo, parque por tipo, parque por área), las líneas de cada parque (o todas), para el parque por antigüedad si cuenta solo esas líneas o todo el parque y si cuenta solo los marcados para renovar, y el papel. Cada recuadro va entero en una hoja: si no cabe al final de una, pasa a la siguiente con su título. Todos los usuarios pueden imprimirlos con un clic (los de la lista, también en CSV). El informe de lista sigue al filtro: si se actualiza el filtro guardado, el informe cambia; el nombre del informe es el título del PDF.
- **Configuración** (*Configuración > General > Plan de renovación*): meses de aviso y estados de GLPI que se excluyen del plan (por ejemplo, equipos dados de baja).

La fecha de compra se toma de la **información financiera** de GLPI, por lo que para ver el panel hacen falta permisos de lectura sobre *Ordenadores* y sobre *Información financiera*. Para modificar la configuración hace falta permiso de actualización sobre *Configuración*.


## Plan de renovación de licencias

- **Panel *Activos > Plan de renovación de licencias***: las licencias de software de GLPI con su fecha de caducidad, las más urgentes primero: 🔴 **Vencida**, 🟠 **Vence pronto** (30 días por defecto, configurable), 🟢 **Al día** y ⚪ **Sin fecha de vencimiento**. Con contadores, búsqueda, filtro por tipo de licencia y estado, uso (asignadas / cantidad) y coste.
- **Pestaña *Resúmenes*** del plan de licencias: una línea por software con todas sus licencias sumadas (número de licencias, en uso / cantidad, licencias por estado, próximo vencimiento y coste); al pulsar un software se ven sus licencias en la lista.
- **Aviso por correo**: una acción automática diaria (*Plan de renovación: aviso por correo de las licencias a punto de vencer*) envía, por entidad, las licencias que entran en el plazo de aviso o que han vencido. Cada licencia se avisa una vez al entrar en el plazo y otra al vencer; si se renueva (nueva fecha de caducidad), se vuelve a avisar. La notificación (*Renewal plan - licenses about to expire*) se envía a los administradores y sus destinatarios se pueden cambiar en *Configuración > Notificaciones*. Requiere tener activadas las notificaciones por correo de GLPI.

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
