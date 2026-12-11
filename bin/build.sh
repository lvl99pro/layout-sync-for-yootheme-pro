#!/usr/bin/env bash
# Builds installable packages into dist/: layoutsync-wordpress-<version>.zip and
# layoutsync-joomla-<version>.zip.
#
# Usage: bin/build.sh [wordpress|joomla|all] [version]   (default: all, 0.0.0-dev)
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
target="${1:-all}"
version="${2:-0.0.0-dev}"
dist="$root/dist"

if [[ ! "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]]; then
    echo "build: invalid version '$version'" >&2
    exit 2
fi

# stage <cms> <folder> <module...>: copies the plugin files and installs the runtime autoloader.
stage() {
    local cms="$1" folder="$2"
    shift 2
    local dir="$dist/$cms/$folder"

    rm -rf "$dir"
    mkdir -p "$dir/modules"
    for module in "$@"; do
        cp -R "$root/modules/$module" "$dir/modules/"
    done
    cp "$root/composer.json" "$root/composer.lock" "$root/LICENSE" "$root/NOTICE" "$dir/"
    # Entry files (Joomla: manifest, services/, src/), with placeholders filled.
    cp -R "$root/build/$cms/." "$dir/"
    while IFS= read -r -d '' file; do
        sed -i -e "s/{{VERSION}}/$version/g" -e "s/{{DATE}}/$(date -u +%Y-%m-%d)/g" "$file"
    done < <(grep -rlZ '{{VERSION}}\|{{DATE}}' "$dir" --include='*.php' --include='*.xml' || true)

    # No runtime dependencies: this only writes vendor/autoload.php for the plugin's classes.
    (cd "$dir" && taskset -c 0-7 composer install --no-dev --no-plugins --no-scripts \
        --optimize-autoloader --classmap-authoritative --no-interaction --quiet)
    rm "$dir/composer.json" "$dir/composer.lock"

    (cd "$dist/$cms" && rm -f "$dist/layoutsync-$cms-$version.zip" && zip -qr "$dist/layoutsync-$cms-$version.zip" "$folder")
    echo "build: $dist/layoutsync-$cms-$version.zip"
}

case "$target" in
    wordpress) stage wordpress layout-sync layoutsync layoutsync-wordpress ;;
    joomla) stage joomla layoutsync layoutsync layoutsync-joomla ;;
    all)
        stage wordpress layout-sync layoutsync layoutsync-wordpress
        stage joomla layoutsync layoutsync layoutsync-joomla
        ;;
    *)
        echo "build: unknown target '$target' (wordpress|joomla|all)" >&2
        exit 2
        ;;
esac
