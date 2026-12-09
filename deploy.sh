#!/usr/bin/env bash
#
# Despliega el plugin GLPI "renewalplan" en el servidor con rsync.
#
# Uso:
#   ./deploy.sh              copia el plugin, ajusta permisos y limpia la caché de GLPI
#   ./deploy.sh --dry-run    muestra qué se copiaría, sin cambiar nada
#   ./deploy.sh --install    además instala/actualiza y activa el plugin por consola
#
# Variables opcionales (para otro servidor o ruta):
#   DEPLOY_HOST=root@info  GLPI_DIR=/var/www/html/glpi  GLPI_ADMIN=glpi  ./deploy.sh
#
# La contraseña SSH se pide una sola vez (conexión SSH compartida); no se guarda.

set -euo pipefail

PLUGIN="renewalplan"
DEPLOY_HOST="${DEPLOY_HOST:-root@info}"
GLPI_DIR="${GLPI_DIR:-/var/www/html/glpi}"
GLPI_ADMIN="${GLPI_ADMIN:-glpi}"   # usuario GLPI para plugin:install (--install)

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SRC="$SCRIPT_DIR/"   # el script vive en la raíz del plugin
DEST="$GLPI_DIR/plugins/$PLUGIN/"

DRY_RUN=0
INSTALL=0
for arg in "$@"; do
    case "$arg" in
        --dry-run) DRY_RUN=1 ;;
        --install) INSTALL=1 ;;
        -h|--help) sed -n '2,13p' "$0"; exit 0 ;;
        *) echo "Opción desconocida: $arg (usa --help)" >&2; exit 1 ;;
    esac
done

info() { printf '\033[0;36m==> %s\033[0m\n' "$*"; }
ok()   { printf '\033[0;32m%s\033[0m\n' "$*"; }
die()  { printf '\033[0;31mERROR: %s\033[0m\n' "$*" >&2; exit 1; }

# --- Comprobaciones locales -------------------------------------------------
[[ -f "$SRC/setup.php" ]] || die "No encuentro $SRC/setup.php"
grep -q "function plugin_version_$PLUGIN" "$SRC/setup.php" || die "$SRC no parece el plugin $PLUGIN"

if git -C "$SRC" rev-parse --git-dir >/dev/null 2>&1; then
    if [[ -n "$(git -C "$SRC" status --porcelain)" ]]; then
        echo "Aviso: hay cambios sin commit en $SRC; se desplegará el estado actual de los ficheros."
    fi
    info "Versión: $(grep -oP "PLUGIN_RENEWALPLAN_VERSION', '\K[^']+" "$SRC/setup.php") (commit $(git -C "$SRC" rev-parse --short HEAD))"
fi

# --- Conexión SSH compartida: la contraseña se pide una vez -----------------
CONTROL_DIR="$(mktemp -d)"
SSH_OPTS=(-o ControlMaster=auto -o "ControlPath=$CONTROL_DIR/%r@%h:%p" -o ControlPersist=120 -o ConnectTimeout=10)
cleanup() {
    ssh "${SSH_OPTS[@]}" -O exit "$DEPLOY_HOST" >/dev/null 2>&1 || true
    rm -rf "$CONTROL_DIR"
}
trap cleanup EXIT

remote() { ssh "${SSH_OPTS[@]}" "$DEPLOY_HOST" "$@"; }

info "Conectando con $DEPLOY_HOST"
remote "test -f '$GLPI_DIR/bin/console' && test -d '$GLPI_DIR/plugins'" \
    || die "No encuentro GLPI en $DEPLOY_HOST:$GLPI_DIR (falta bin/console o plugins/)"

GLPI_VERSION="$(remote "grep -m1 \"'GLPI_VERSION'\" '$GLPI_DIR/src/autoload/constants.php' 2>/dev/null | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' || true")"
info "GLPI en el servidor: ${GLPI_VERSION:-desconocida}"
if [[ -n "$GLPI_VERSION" && "$GLPI_VERSION" != 11.* ]]; then
    die "El plugin requiere GLPI 11.0.x y el servidor tiene $GLPI_VERSION"
fi

# Usuario del servidor web = propietario de la carpeta files/ de GLPI
WEB_OWNER="$(remote "stat -c '%U:%G' '$GLPI_DIR/files'")"
info "Propietario para los ficheros: $WEB_OWNER"

# --- Copia ------------------------------------------------------------------
RSYNC_OPTS=(-rlptv --delete --chmod=D755,F644
    --exclude .git/ --exclude .github/ --exclude tests/ --exclude tools/
    --exclude vendor/ --exclude node_modules/ --exclude '.gitignore'
    --exclude '.php-cs-fixer.php' --exclude '.twig_cs.dist.php' --exclude '.glpi-coverage.json'
    --exclude 'phpstan.neon' --exclude 'phpunit.xml' --exclude 'psalm.xml' --exclude 'rector.php'
    --exclude 'Makefile' --exclude '*.po' --exclude 'deploy.sh')
[[ $DRY_RUN -eq 1 ]] && RSYNC_OPTS+=(--dry-run)

info "Copiando $SRC -> $DEPLOY_HOST:$DEST$([[ $DRY_RUN -eq 1 ]] && echo ' (simulación)')"
remote "mkdir -p '$DEST'"
rsync "${RSYNC_OPTS[@]}" -e "ssh ${SSH_OPTS[*]}" "$SRC" "$DEPLOY_HOST:$DEST"

if [[ $DRY_RUN -eq 1 ]]; then
    ok "Simulación terminada: no se ha cambiado nada."
    exit 0
fi

# --- Permisos, caché e instalación -----------------------------------------
WEB_USER="${WEB_OWNER%%:*}"
info "Ajustando permisos y limpiando la caché de GLPI"
remote "chown -R '$WEB_OWNER' '$DEST' && cd '$GLPI_DIR' && su -s /bin/sh '$WEB_USER' -c 'php bin/console cache:clear'"

if [[ $INSTALL -eq 1 ]]; then
    info "Instalando/actualizando y activando el plugin"
    remote "cd '$GLPI_DIR' && su -s /bin/sh '$WEB_USER' -c 'php bin/console plugin:install $PLUGIN --username=$GLPI_ADMIN; php bin/console plugin:activate $PLUGIN'" || true
fi

info "Estado del plugin en GLPI"
remote "cd '$GLPI_DIR' && su -s /bin/sh '$WEB_USER' -c 'php bin/console plugin:list' | grep -i -E 'Directory|$PLUGIN' || echo '  (no aparece en plugin:list)'"

ok "Despliegue terminado."
[[ $INSTALL -eq 0 ]] && echo "Siguiente paso: Configuración > Plugins > Instalar/Actualizar y Activar \"Renewal Plan\" (o vuelve a ejecutar con --install)."
exit 0
