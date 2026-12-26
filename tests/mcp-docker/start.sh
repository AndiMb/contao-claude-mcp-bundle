#!/usr/bin/env bash
# Startet ein Wegwerf-Contao auf http://localhost:8099 und installiert das Bundle darin.
#   start.sh [full|minimal] [pfad/zum/paket.zip]
#   CONTAO=5.3 PHP=8.2 PORT=8098 start.sh full   # andere Fassung, läuft neben der ersten
# Ohne ZIP wird der Arbeitsstand eingebunden, mit ZIP genau dieses Paket installiert (wie im Contao Manager).
set -euo pipefail
export MSYS_NO_PATHCONV=1
V="${1:-full}"; ZIP="${2:-}"; CONTAO="${CONTAO:-5.7}"; PHP="${PHP:-8.4}"; PORT="${PORT:-8099}"; N="cmcp$PORT"
P="$(cd "$(dirname "$0")/../.." && (pwd -W 2>/dev/null || pwd))"
docker build -q --target "$V" --build-arg "CONTAO=$CONTAO" --build-arg "PHP=$PHP" -t "cmcp-test:$V-$CONTAO" "$P/tests/mcp-docker" >/dev/null
docker network create cmcp >/dev/null 2>&1 || true
docker rm -f $N-db $N-web >/dev/null 2>&1 || true
docker run -d --name $N-db --network cmcp -e MARIADB_ROOT_PASSWORD=test -e MARIADB_DATABASE=contao mariadb:11 >/dev/null
docker run -d --name $N-web --network cmcp -p 127.0.0.1:$PORT:80 -v "$P:/bundle:ro" -e APP_ENV=prod -e APP_SECRET=testtesttesttesttesttesttesttest \
  -e DATABASE_URL="mysql://root:test@$N-db:3306/contao?serverVersion=11.8.0-MariaDB&charset=utf8mb4" "cmcp-test:$V-$CONTAO" >/dev/null
W="docker exec -w /var/www/html $N-web"
$W mkdir -p config files/bilder files/theme
if [ "$V" = full ]; then
  docker cp "$P/tests/mcp-docker/config.yaml" $N-web:/var/www/html/config/config.yaml >/dev/null
  docker cp "$P/tests/mcp-docker/templates/." $N-web:/var/www/html/templates/ >/dev/null
  docker cp "$P/tests/mcp-docker/contao" $N-web:/var/www/html/ >/dev/null
  docker cp "$P/tests/mcp-docker/icons.svg" $N-web:/var/www/html/files/theme/icons.svg >/dev/null
else
  $W sh -c 'printf "contao_claude_mcp:\n    require_two_factor: false\n" > config/config.yaml'
fi
if [ -n "$ZIP" ]; then
  $W mkdir -p /pakete; docker cp "$ZIP" $N-web:/pakete/ >/dev/null
  $W composer config repositories.bundle artifact /pakete
else
  $W composer config repositories.bundle '{"type":"path","url":"/bundle","options":{"symlink":true,"versions":{"andimb/contao-claude-mcp-bundle":"0.0.1"}}}'
fi
for i in $(seq 1 60); do docker exec $N-db mariadb -uroot -ptest -e 'select 1' contao >/dev/null 2>&1 && break; sleep 1; done
$W composer require --no-interaction andimb/contao-claude-mcp-bundle 2>&1 | tail -3
$W php vendor/bin/contao-console contao:migrate --no-interaction --no-backup | tail -3
$W php vendor/bin/contao-console contao:user:create --username=tester --name=Tester --email=t@example.org --password=Testpasswort123 --admin --language=de --no-interaction | tail -2
$W php vendor/bin/contao-console contao:filesync >/dev/null
docker exec $N-web chown -R www-data:www-data /var/www/html/var /var/www/html/files /var/www/html/assets /var/www/html/public /var/www/html/system
