"""Проверка локальных точек сбора без вывода метрик, запросов и журналов."""
import json
import sys
import time
from urllib.parse import urlencode
from urllib.request import build_opener, ProxyHandler

http = build_opener(ProxyHandler({}))


def read(port, path):
    with http.open(f"http://127.0.0.1:{port}/{path}", timeout=5) as response:
        return response.read().decode()


def check_node():
    data = read(19100, "metrics")
    missing = [metric for metric in ("node_cpu_seconds_total", "node_memory_MemTotal_bytes",
               "node_network_receive_bytes_total", "node_filesystem_avail_bytes")
               if not any(line.startswith(metric) for line in data.splitlines())]
    if missing:
        raise ValueError(f"Missing host metrics: {missing}")


def check_containers():
    lines = read(18080, "metrics").splitlines()
    expected = ("vk19-app", "vk19-queue", "vk19-scheduler", "vk19-mysql", "vk19-nginx")
    for metric in ("container_cpu_usage_seconds_total", "container_memory_working_set_bytes",
                   "container_network_receive_bytes_total"):
        samples = [line for line in lines if line.startswith(metric + "{")]
        missing = [name for name in expected if not any(f'name="{name}"' in line for line in samples)]
        if missing:
            raise ValueError(f"{metric}: {len(samples)} samples, missing {missing}")


def check_logs():
    if read(13100, "ready").strip() != "ready":
        raise ValueError("Loki not ready")
    query = '{job="vk19-monitoring",environment="production",host="vk19"} |= "' + sys.argv[1] + '"'
    path = "loki/api/v1/query_range?" + urlencode({"query": query, "since": "15m", "limit": 5})
    streams = json.loads(read(13100, path))["data"]["result"]
    for stream in streams:
        for _, line in stream["values"]:
            if json.loads(line).get("event_name") == "monitoring.probe":
                return
    raise ValueError("Monitoring probe not received")


pending = {fn.__name__: fn for fn in (check_node, check_containers, check_logs)}
deadline = time.monotonic() + 120
while pending and time.monotonic() < deadline:
    for name, check in list(pending.items()):
        try:
            check()
        except (OSError, ValueError, KeyError) as error:
            print(name, str(error)[:220], flush=True)
        else:
            print(name, "OK", flush=True)
            del pending[name]
    if pending:
        time.sleep(5)
sys.exit(int(bool(pending)))
