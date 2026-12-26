"""Synthetic parser tests: never start Artisan or contact a storefront."""
import copy
import importlib.util
import json
from pathlib import Path
import sys
import types
import unittest

# Windows supports parser unit tests; the installed entry remains Linux-only.
if sys.platform == "win32":
    sys.modules.setdefault("pwd", types.ModuleType("pwd"))
spec = importlib.util.spec_from_file_location("probe", Path(__file__).with_name("tenantify-health-ci-probe.py"))
probe = importlib.util.module_from_spec(spec)
spec.loader.exec_module(probe)

BASE = {
    "active_tenants": 2, "managed_hosts": 3, "healthy_hosts": 3,
    "active_with_healthy_managed_host": 2, "active_without_healthy_managed_host": 0,
    "failed_hosts": 0, "deadline_unchecked_hosts": 0, "active_without_domains": 0,
    "active_without_eligible_managed_host": 0, "invalid_registered_domains": 0,
    "maintenance_hosts": 0, "closed_hosts": 0, "legacy_nonpublic_aliases_unchecked": 0,
    "custom_domains_unchecked": 0, "unverified_domains_unchecked": 0, "unrouted_domains_unchecked": 0,
    "api_up": "passed", "storefront_maintenance": False, "merchant_auth_gate": "passed",
    "platform_auth_gate": "passed", "overall_status": "required_probes_passed",
    "storefront_coverage": "all_discovered_active_managed_hosts_healthy",
}
V2 = {
    "subscription_closed_hosts": 2, "healthy_hosts": 1,
    "active_with_healthy_managed_host": 1, "active_without_healthy_managed_host": 1,
    "active_with_verified_managed_host": 2, "active_without_verified_managed_host": 0,
    "active_with_subscription_closed_only_managed_host": 1, "active_with_mixed_sale_policy_managed_hosts": 0,
    "overall_status": "required_probes_passed_with_incomplete_coverage", "storefront_coverage": "incomplete",
}


def payload(summary, rows=None):
    rows = rows or [("fixture-a.invalid", "healthy"), ("fixture-b.invalid", "subscription_closed"), ("fixture-c.invalid", "subscription_closed")]
    return "api_up: 200\n" + "".join(f"storefront={host} homepage=200 status=200 shop_info=200 outcome={status}\n" for host,status in rows) + "HEALTH_CHECK_SUMMARY " + json.dumps(summary) + "\n"


class ProbeTest(unittest.TestCase):
    def test_schema1_preserves_old_strict_gate_and_no_identifiers(self):
        p = payload(BASE, [("one.invalid", "healthy"), ("alias.invalid", "healthy"), ("two.invalid", "healthy")])
        passed, rows, result = probe.parse(p, 0)
        self.assertTrue(passed)
        self.assertEqual(result["schema"], 1)
        self.assertEqual(result["healthy_rows"], 3)
        self.assertNotIn("verified_hosts", result)
        self.assertNotIn(".invalid", json.dumps([rows, result]))
        self.assertFalse(probe.parse(payload(BASE), 0)[0])

    def test_schema2_separates_closed_hosts_and_preserves_all_http_counts(self):
        passed, rows, result = probe.parse(payload(BASE | V2), 0)
        self.assertTrue(passed)
        self.assertEqual(result["schema"], 2)
        self.assertEqual(result["healthy_rows"], 1)
        self.assertEqual(result["subscription_closed_rows"], 2)
        self.assertEqual(result["verified_hosts"], 3)
        self.assertEqual(result["verified_rows"], 3)
        self.assertEqual(result["active_with_subscription_closed_only_managed_host"], 1)
        self.assertEqual(result["homepage_http_200"], 3)
        self.assertNotIn(".invalid", json.dumps([rows, result]))

    def test_schema2_all_open_is_valid(self):
        values = BASE | {k: 0 for k in V2 if k.startswith("subscription_closed") or k.startswith("active_without_verified") or k.startswith("active_with_subscription_closed") or k.startswith("active_with_mixed")}
        values["active_with_verified_managed_host"] = 2
        p = payload(values, [("one.invalid", "healthy"), ("alias.invalid", "healthy"), ("two.invalid", "healthy")])
        self.assertTrue(probe.parse(p, 0)[0])

    def test_every_failure_count_is_fail_closed(self):
        for key in ["failed_hosts", "deadline_unchecked_hosts", "active_without_domains", "active_without_eligible_managed_host", "invalid_registered_domains", "maintenance_hosts", "closed_hosts", "active_without_verified_managed_host", "active_with_mixed_sale_policy_managed_hosts"]:
            with self.subTest(key=key):
                self.assertFalse(probe.parse(payload(BASE | V2 | {key: 1}), 0)[0])

    def test_bad_or_partial_counts_do_not_fall_back_to_legacy(self):
        for key, value in [("subscription_closed_hosts",1),("healthy_hosts",2),("active_tenants",3),("active_with_verified_managed_host",1),("active_with_healthy_managed_host",2),("active_without_healthy_managed_host",0),("active_with_subscription_closed_only_managed_host",2),("active_tenants",True),("managed_hosts",-1),("managed_hosts","3"),("merchant_auth_gate","failed"),("platform_auth_gate","failed"),("storefront_maintenance",True),("storefront_coverage","all_discovered_active_managed_hosts_healthy")]:
            with self.subTest(key=key,value=value):
                self.assertFalse(probe.parse(payload(BASE | V2 | {key:value}),0)[0])
        for key in V2:
            if key not in BASE:
                values=BASE | V2; del values[key]
                with self.subTest(removed=key):
                    self.assertFalse(probe.parse(payload(values),0)[0])

    def test_rows_fail_on_duplicate_unknown_non200_or_missing(self):
        valid = payload(BASE | V2)
        for p in [valid.replace("fixture-c.invalid", "fixture-b.invalid"),valid.replace("outcome=subscription_closed", "outcome=unexpected"),valid.replace("outcome=subscription_closed", "outcome=closed"),valid.replace("outcome=subscription_closed", "outcome=maintenance"),valid.replace("shop_info=200", "shop_info=503"),valid.replace("status=200", "status=401"),valid.replace("homepage=200", "homepage=302"),valid.replace("api_up: 200", "api_up: 500"),valid.replace("api_up: 200", "api_up: 200\napi_up: 200"), "\n".join(valid.splitlines()[:-1]),valid+valid.splitlines()[-1]+"\n",valid.replace("storefront=fixture-c.invalid homepage=200 status=200 shop_info=200 outcome=subscription_closed\n","")]:
            self.assertFalse(probe.parse(p, 0)[0])
        self.assertFalse(probe.parse(valid, 1)[0])


if __name__ == "__main__":
    unittest.main()
