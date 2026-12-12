#!/bin/sh
# Alle Tests von ShellyIR (PHP-CLI und Python 3 nötig, kein Symcon)
cd "$(dirname "$0")/.." || exit 1
for f in $(find . -name '*.php'); do php -l "$f" >/dev/null || exit 1; done
php tests/codec.php && python3 tests/check_locale.py && php tests/sim.php && php tests/sim.php en
