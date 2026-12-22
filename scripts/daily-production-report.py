"""Collect a minimal VK19 report on the production monitoring host."""

import argparse
import json
import subprocess
from collections import Counter
from datetime import datetime, timedelta, timezone
from urllib.parse import urlencode

CONTAINER = "app-monitoring-grafana-1"
KRASNOYARSK = timezone(timedelta(hours=7))
STREAM = '{job="vk19-monitoring",environment="production",host="vk19"}'
LIMIT = 5000

DATABASE_REPORT = r"""<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = $app['db']->connection();
$db->statement('SET SESSION TRANSACTION READ ONLY');
$db->beginTransaction();
try {
    [$start, $end] = array_map(
        fn ($epoch) => Illuminate\Support\Carbon::createFromTimestamp((int) $epoch, config('app.timezone')),
        array_slice($argv, 1)
    );
    $offers = $db->table('offers')->where('created_at', '>=', $start)->where('created_at', '<', $end)
        ->orderBy('id')->get(['id', 'code', 'created_at', 'is_draft', 'skip_reason']);
    $publications = $db->table('publications')->whereIn('offer_id', $offers->pluck('id'))
        ->orderBy('id')->get(['id', 'offer_id', 'channel', 'state', 'scenario', 'reason']);
    $tasks = $db->table('publication_tasks')->whereIn('publication_id', $publications->pluck('id'))
        ->orderBy('id')->get(['id', 'publication_id', 'type', 'status']);
    echo json_encode(compact('offers', 'publications', 'tasks'), JSON_THROW_ON_ERROR);
} finally {
    $db->rollBack();
}
"""


def query(service, path, **parameters):
    url = f"http://{service}{path}?{urlencode(parameters)}"
    response = json.loads(subprocess.check_output(
        ["docker", "exec", CONTAINER, "curl", "-fsS", "--max-time", "20", url],
        timeout=30,
    ))
    if response["status"] != "success":
        raise RuntimeError(f"Query failed for {service}")
    return response["data"]["result"]


def log_contexts(event, start, end):
    """Split busy intervals so Loki's result limit never silently drops events."""
    streams = query(
        "loki:3100", "/loki/api/v1/query_range",
        query=f'{STREAM} | json | event_name="{event}" | __error__=""',
        start=start, end=end - 1, limit=LIMIT, direction="forward",
    )
    rows = [item for stream in streams for item in stream["values"]]
    if len(rows) >= LIMIT:
        middle = (start + end) // 2
        if middle == start:
            raise RuntimeError("Too many Loki events at the same timestamp")
        return log_contexts(event, start, middle) + log_contexts(event, middle, end)
    contexts = []
    for _, line in sorted(rows, key=lambda row: int(row[0])):
        entry = json.loads(line)
        contexts.append({**entry["context"], "http_status": entry.get("http_status")})
    return contexts


def collect(end):
    start = end - timedelta(hours=24)
    start_seconds, end_seconds = int(start.timestamp()), int(end.timestamp())
    report = json.loads(subprocess.check_output(
        ["docker", "exec", "-i", "-u", "www-data", "vk19-app",
         "php", "--", str(start_seconds), str(end_seconds)],
        input=DATABASE_REPORT.encode(), timeout=45,
    ))
    report["period"] = [instant.astimezone(KRASNOYARSK).isoformat() for instant in (start, end)]
    for event in ("webhook.response", "webhook.offer", "publication.task"):
        start_ns, end_ns = start_seconds * 10**9, end_seconds * 10**9
        contexts = log_contexts(event, start_ns, end_ns)
        if event == "webhook.response":
            report["requests_by_http_status"] = dict(Counter(row["http_status"] for row in contexts))
            report["received_items"] = sum(row["received"] for row in contexts)
        elif event == "webhook.offer":
            report["webhook_offers"] = [
                {key: row.get(key) for key in ("offer_id", "code", "result")} for row in contexts
            ]
        else:
            publication_ids = {row["id"] for row in report["publications"]}
            report["other_task_transitions"] = [
                {key: row.get(key) for key in ("publication_id", "task_id", "type", "status", "reason_code")}
                for row in contexts if row["publication_id"] not in publication_ids
            ]
    report["monitoring_targets"] = {
        row["metric"]["job"]: row["value"][1]
        for row in query("prometheus:9090", "/api/v1/query", query="up")
    }
    return report


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--end", type=datetime.fromisoformat, help="ISO 8601 timestamp with timezone")
    end = parser.parse_args().end or datetime.now(timezone.utc)
    if end.utcoffset() is None:
        parser.error("--end requires a timezone")
    print(json.dumps(collect(end), ensure_ascii=False))


if __name__ == "__main__":
    main()
