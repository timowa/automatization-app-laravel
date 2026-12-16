#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")"
: "${VK19_LOG_DIR:?Set VK19_LOG_DIR}"
export DOCKER_GID="$(stat -c %g /var/run/docker.sock)"
export LOG_GID="$(docker exec -u www-data vk19-app id -g)"

compose() {
  docker compose -p vk19-monitoring -f compose.yml "$@"
}

case "${1:-}" in
  deploy)
    # Создать каталог от имени PHP, не меняя владельцев и права существующих файлов.
    docker exec -u www-data vk19-app mkdir -p /var/www/html/storage/logs/monitoring
    test -d "$VK19_LOG_DIR"
    compose config --quiet
    compose pull --quiet
    compose run --rm --no-deps loki -config.file=/etc/loki/vk19.yaml -verify-config=true
    compose run --rm --no-deps alloy validate /etc/alloy/config.alloy
    compose run --rm --no-deps docker-reader -t
    compose up -d
    ;;
  check) ;;
  *) echo "Usage: bash manage.sh deploy|check" >&2; exit 2 ;;
esac

# Одно служебное событие проверяет весь путь от форматтера Laravel до Loki.
# Не обращаемся к /offer и не создаём записи в базе.
probe="$(cat /proc/sys/kernel/random/uuid)"
docker exec -u www-data vk19-app php -r '
    require "vendor/autoload.php";
    $app = require "bootstrap/app.php";
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    if (!config("metrics.token")) { exit(1); }
    Illuminate\Support\Facades\Log::channel("monitoring")->info("Monitoring pipeline probe", [
        "event_name" => "monitoring.probe", "probe_id" => $argv[1],
    ]);
' "$probe"

if ! python3 check.py "$probe"; then
  compose ps --all
  compose logs --tail=20 cadvisor docker-reader loki alloy 2>&1 |
    grep -Ei 'error|fatal|denied|failed|not found|refused' | cut -c1-280 || true
  exit 1
fi

compose ps
ss -ltn | awk '$4 ~ /:(19100|18080|13100)$/ {print "Listening:",$4; if ($4 !~ /^127[.]0[.]0[.]1:/) exit 1}'
