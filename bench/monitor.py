# Runs a command and samples the whole process tree: peak summed RSS and total CPU seconds.
# Usage: python monitor.py -- cmd args...
import json, subprocess, sys, time
import psutil
cmd = sys.argv[sys.argv.index("--") + 1:]
env = dict(__import__("os").environ, __EGL_VENDOR_LIBRARY_FILENAMES="/usr/share/glvnd/egl_vendor.d/10_nvidia.json", __NV_PRIME_RENDER_OFFLOAD="1")
p = subprocess.Popen(cmd, stdout=subprocess.PIPE, env=env)
root = psutil.Process(p.pid); peak = 0; cpu = {}
while p.poll() is None:
    try:
        procs = [root] + root.children(recursive=True)
        rss = 0
        for q in procs:
            try:
                rss += q.memory_info().rss; t = q.cpu_times(); cpu[q.pid] = t.user + t.system
            except psutil.Error: pass
        peak = max(peak, rss)
    except psutil.Error: pass
    time.sleep(0.05)
out = p.stdout.read().decode().strip().splitlines()
res = json.loads(out[-1]) if out else {}
res["tree_peak_rss_mb"] = round(peak / 1e6, 1); res["tree_cpu_s"] = round(sum(cpu.values()), 1)
print(json.dumps(res))
