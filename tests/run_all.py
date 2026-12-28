"""Runs every backend test suite in turn and prints a summary. Usage: python tests/run_all.py"""
import os, subprocess, sys, time

HERE = os.path.dirname(os.path.abspath(__file__))
SUITES = ['api_test.py', 'security_test.py', 'ai_test.py']
summary = []
for name in SUITES:
    print(f'\n######## {name}', flush=True)
    started = time.time()
    code = subprocess.call([sys.executable, os.path.join(HERE, name)], cwd=HERE)
    summary.append((name, code, time.time() - started))
    subprocess.call([sys.executable, '-c', 'from common import sql; sql("DELETE FROM rate_limits")'], cwd=HERE)

print('\n======== Summary')
for name, code, secs in summary:
    print(f"{'OK  ' if code == 0 else 'FAIL'}  {name}  ({secs:.0f}s)")
sys.exit(0 if all(code == 0 for _, code, _ in summary) else 1)
