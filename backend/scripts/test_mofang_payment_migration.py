import importlib.util
import sys
import unittest
from pathlib import Path


SCRIPT_PATH = Path(__file__).with_name("mofang_to_turaidc_migrator.py")
SPEC = importlib.util.spec_from_file_location("mofang_migrator", SCRIPT_PATH)
assert SPEC and SPEC.loader
migrator_module = importlib.util.module_from_spec(SPEC)
sys.modules[SPEC.name] = migrator_module
SPEC.loader.exec_module(migrator_module)


class MofangPaymentMigrationTest(unittest.TestCase):
    def test_gateway_mapping_accepts_only_known_third_party_channels(self):
        mapper = migrator_module._mofang_payment_gateway

        self.assertEqual("alipay", mapper(" AliPay "))
        self.assertEqual("epay", mapper("EpayAlipay"))
        self.assertEqual("epay", mapper("EpayWxpay"))
        self.assertEqual("epay", mapper("NewEpayAlipay"))
        self.assertEqual("epay", mapper("NewEpayWxpay"))
        self.assertIsNone(mapper("balance"))
        self.assertIsNone(mapper("manual"))
        self.assertIsNone(mapper(""))

    def test_only_paid_or_refunded_source_invoices_are_settled(self):
        is_settled = migrator_module._mofang_invoice_is_settled

        self.assertTrue(is_settled("Paid"))
        self.assertTrue(is_settled("Refunded"))
        self.assertFalse(is_settled("Unpaid"))
        self.assertFalse(is_settled("Cancelled"))
        self.assertFalse(is_settled(None))

    def test_payment_requires_matching_target_user_and_settled_invoice(self):
        module = migrator_module
        payment_mapper = next(mapper for mapper in module.MAPPERS if mapper.target_table == "payments")
        migrator = module.Migrator(
            dump_path=Path("/tmp/source.sql"),
            db_config=module.DbConfig(),
            dry_run=True,
            payments_only=True,
        )
        migrator._source_invoice_statuses = {90: "Paid"}
        migrator._target_user_ids = {7}
        migrator._target_invoices = {90: {"user_id": 7, "order_id": 3, "status": 1}}

        source = {
            "id": 42,
            "uid": 7,
            "invoice_id": 90,
            "gateway": "NewEpayAlipay",
            "trans_id": "transaction-42",
            "amount_in": "10.00",
            "currency": "CNY",
            "pay_time": 1794012282,
            "create_time": 1794012200,
            "update_time": 1794012200,
        }
        mapped = payment_mapper.map_row(source)
        migrator._post_map_fix(payment_mapper, mapped, source)

        self.assertEqual("MFACC-42", mapped["payment_no"])
        self.assertEqual("epay", mapped["gateway_key"])
        self.assertEqual(90, mapped["invoice_id"])
        self.assertEqual(7, mapped["user_id"])
        self.assertEqual(3, mapped["order_id"])
        self.assertEqual(1, mapped["status"])
        self.assertIsNone(mapped["plugin_id"])

        duplicate_trade = payment_mapper.map_row({**source, "id": 43})
        migrator._post_map_fix(payment_mapper, duplicate_trade, {**source, "id": 43})
        self.assertEqual({}, duplicate_trade)
        self.assertIn("MFACC-43", migrator._duplicate_payment_numbers)

        migrator._source_invoice_statuses[91] = "Paid"
        migrator._target_invoices[91] = {"user_id": 7, "order_id": 4, "status": 1}
        same_trade_different_invoice = payment_mapper.map_row({**source, "id": 45, "invoice_id": 91})
        migrator._post_map_fix(payment_mapper, same_trade_different_invoice, {**source, "id": 45, "invoice_id": 91})
        self.assertEqual("MFACC-45", same_trade_different_invoice["payment_no"])
        self.assertEqual("transaction-42", same_trade_different_invoice["trade_no"])

        deleted_source = {**source, "id": 44, "delete_time": 1}
        deleted_payment = payment_mapper.map_row(deleted_source)
        migrator._post_map_fix(payment_mapper, deleted_payment, deleted_source)
        self.assertEqual({}, deleted_payment)
        self.assertEqual(1, migrator._payment_skip_reasons["源流水已删除"])

        migrator._target_invoices[90]["user_id"] = 8
        mismatched = payment_mapper.map_row(source)
        migrator._post_map_fix(payment_mapper, mismatched, source)
        self.assertEqual({}, mismatched)

    def test_matching_existing_migration_payment_is_skipped(self):
        module = migrator_module
        payment_mapper = next(mapper for mapper in module.MAPPERS if mapper.target_table == "payments")
        migrator = module.Migrator(
            dump_path=Path("/tmp/source.sql"),
            db_config=module.DbConfig(),
            dry_run=True,
            payments_only=True,
        )
        migrator._source_invoice_statuses = {90: "Paid"}
        migrator._target_user_ids = {7}
        migrator._target_invoices = {90: {"user_id": 7, "order_id": 3, "status": 1}}
        migrator._existing_migration_payments = {
            "MFACC-42": {
                "user_id": 7,
                "invoice_id": 90,
                "order_id": 3,
                "gateway_key": "epay",
                "trade_no": "transaction-42",
                "amount": "10.00",
                "currency": "CNY",
                "status": 1,
            }
        }
        source = {
            "id": 42,
            "uid": 7,
            "invoice_id": 90,
            "gateway": "NewEpayAlipay",
            "trans_id": "transaction-42",
            "amount_in": "10.00",
            "currency": "CNY",
            "pay_time": 1794012282,
        }

        mapped = payment_mapper.map_row(source)
        migrator._post_map_fix(payment_mapper, mapped, source)

        self.assertEqual({}, mapped)


if __name__ == "__main__":
    unittest.main()
