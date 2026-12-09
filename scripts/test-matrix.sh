#!/usr/bin/env bash
# Runs the suite on Laravel 9 and Laravel 12 (separate installs under .matrix/, never touching the package's own vendor).
set -euo pipefail
cd "$(dirname "$0")/.."
run() { # name testbench phpunit
  local dir=".matrix/$1"
  rm -rf "$dir"; mkdir -p "$dir"
  rsync -a --exclude .matrix --exclude vendor --exclude .git --exclude docs ./ "$dir/"
  ( cd "$dir"
    composer config minimum-stability stable >/dev/null
    composer config audit.block-insecure false >/dev/null   # Laravel 9 is EOL: the matrix tests it anyway
    composer require --dev "orchestra/testbench:$2" "phpunit/phpunit:$3" --no-interaction --no-progress -W 2>&1 | tail -3
    php -r 'require "vendor/autoload.php"; echo "Laravel ", Illuminate\Foundation\Application::VERSION, " on PHP ", PHP_VERSION, PHP_EOL;'
    vendor/bin/phpunit )
}
run l9 '^7.0' '^9.5'
run l12 '^10.0' '^11.0'
