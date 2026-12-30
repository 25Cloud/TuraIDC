import importlib.util
import sys
import unittest
from pathlib import Path


SCRIPT_PATH = Path(__file__).with_name("mofang_to_turaidc_migrator.py")
SPEC = importlib.util.spec_from_file_location("mofang_migrator_enhancements", SCRIPT_PATH)
assert SPEC and SPEC.loader
migrator_module = importlib.util.module_from_spec(SPEC)
sys.modules[SPEC.name] = migrator_module
SPEC.loader.exec_module(migrator_module)


class MofangMigratorEnhancementsTest(unittest.TestCase):
    def migrator(self, *, payments_only=False):
        return migrator_module.Migrator(
            dump_path=Path("source.sql"),
            db_config=migrator_module.DbConfig(),
            dry_run=True,
            payments_only=payments_only,
        )

    @staticmethod
    def mapper(source_table, target_table):
        return next(
            m
            for m in migrator_module.MAPPERS
            if m.source_table == source_table and m.target_table == target_table
        )

    def test_three_level_group_mapping_and_id_offsets(self):
        migrator = self.migrator()
        migrator._first_product_group_ids = {
            "vps": 58,
            "dedicated": 86,
            "hosting": 87,
            "domain": 88,
            "other": 89,
        }

        first_mapper = self.mapper("shd_product_first_groups", "second_product_groups")
        first_source = {"id": 5, "name": "云服务器", "order": 1, "hidden": 0, "create_time": 0, "update_time": 0}
        first = first_mapper.map_row(first_source)
        migrator._post_map_fix(first_mapper, first, first_source)
        self.assertEqual(105, first["id"])
        self.assertEqual(58, first["first_product_group_id"])

        second_mapper = self.mapper("shd_product_groups", "third_product_groups")
        second_source = {"id": 12, "gid": 5, "name": "华东线路", "order": 1, "hidden": 0, "create_time": 0, "update_time": 0}
        second = second_mapper.map_row(second_source)
        migrator._post_map_fix(second_mapper, second, second_source)
        self.assertEqual(1012, second["id"])
        self.assertEqual(105, second["second_product_group_id"])
        self.assertEqual("华东线路", second["name"])

        product_mapper = self.mapper("shd_products", "products")
        product = product_mapper.map_row({"id": 7, "gid": 12, "name": "云主机", "type": "vps", "qty": 5, "retired": "0", "hidden": "0", "order": 1})
        self.assertEqual(1012, product["product_group_id"])
        self.assertEqual(1, product["status"])

        other_first = first_mapper.map_row({**first_source, "id": 6, "name": "游戏云"})
        migrator._post_map_fix(first_mapper, other_first, {**first_source, "id": 6, "name": "游戏云"})
        self.assertEqual(86, other_first["first_product_group_id"])
        unknown_first = first_mapper.map_row({**first_source, "id": 8, "name": "未知分类"})
        migrator._post_map_fix(first_mapper, unknown_first, {**first_source, "id": 8, "name": "未知分类"})
        self.assertEqual(89, unknown_first["first_product_group_id"])

        # 同一父级下重名 slug 使用 legacy-<id>，不覆盖既有分组。
        duplicate_source = {**second_source, "id": 13, "name": "华东线路"}
        duplicate = second_mapper.map_row(duplicate_source)
        migrator._post_map_fix(second_mapper, duplicate, duplicate_source)
        self.assertEqual("legacy-1013", duplicate["slug"])

    def test_order_and_invoice_paid_amount_is_not_blindly_copied_from_total(self):
        migrator = self.migrator()
        order_mapper = self.mapper("shd_orders", "orders")
        invoice_mapper = self.mapper("shd_invoices", "invoices")

        unpaid_order = order_mapper.map_row({"id": 1, "uid": 7, "ordernum": "O-1", "amount": "100.00", "promo_value": "0", "status": "Pending", "pay_time": 0})
        migrator._post_map_fix(order_mapper, unpaid_order, {"id": 1, "status": "Pending", "pay_time": 0, "amount": "100.00"})
        self.assertEqual(0, unpaid_order["paid_amount"])

        paid_order = order_mapper.map_row({"id": 2, "uid": 7, "ordernum": "O-2", "amount": "100.00", "promo_value": "0", "status": "Active", "pay_time": 1767312000})
        migrator._post_map_fix(order_mapper, paid_order, {"id": 2, "status": "Active", "pay_time": 1767312000, "amount": "100.00"})
        self.assertEqual(100.0, paid_order["paid_amount"])

        cancelled_paid = order_mapper.map_row({"id": 3, "uid": 7, "ordernum": "O-3", "amount": "100.00", "promo_value": "0", "status": "Cancelled", "pay_time": 1767312000})
        migrator._post_map_fix(order_mapper, cancelled_paid, {"id": 3, "status": "Cancelled", "pay_time": 1767312000, "amount": "100.00"})
        self.assertEqual(0, cancelled_paid["paid_amount"])

        paid_invoice = invoice_mapper.map_row({"id": 10, "uid": 7, "invoice_num": "INV10", "total": "100.00", "subtotal": "95.00", "credit": "0", "type": "product", "status": "Paid"})
        migrator._post_map_fix(invoice_mapper, paid_invoice, {"id": 10, "status": "Paid", "total": "100.00", "subtotal": "95.00"})
        self.assertEqual(100.0, paid_invoice["paid_amount"])

        unpaid_invoice = invoice_mapper.map_row({"id": 11, "uid": 7, "invoice_num": "INV11", "total": "100.00", "subtotal": "95.00", "credit": "0", "type": "product", "status": "Unpaid"})
        migrator._post_map_fix(invoice_mapper, unpaid_invoice, {"id": 11, "status": "Unpaid", "total": "100.00", "subtotal": "95.00"})
        self.assertEqual(0, unpaid_invoice["paid_amount"])

        refunded_source = {
            "id": 12,
            "uid": 7,
            "invoice_num": "INV12",
            "total": "100.00",
            "subtotal": "95.00",
            "credit": "0",
            "type": "product",
            "status": "Refunded",
            "notes": "原备注",
            "refund_time": 1767398400,
            "refund_amount": "100.00",
            "refund_reason": "用户申请退款",
            "refund_method": "balance",
            "refund_trace_id": "RF-12",
        }
        refunded_invoice = invoice_mapper.map_row(refunded_source)
        migrator._post_map_fix(invoice_mapper, refunded_invoice, refunded_source)
        self.assertEqual(5, refunded_invoice["status"])
        self.assertEqual(100.0, refunded_invoice["paid_amount"])
        self.assertEqual(100.0, refunded_invoice["refund_amount"])
        self.assertEqual(migrator_module._ts(1767398400), refunded_invoice["refunded_at"])
        self.assertEqual("balance", refunded_invoice["refund_method"])
        self.assertEqual("RF-12", refunded_invoice["refund_trace_id"])
        self.assertEqual("原备注；退款原因：用户申请退款", refunded_invoice["remark"])

        refunded_without_refund_fields = invoice_mapper.map_row({
            "id": 13, "uid": 7, "invoice_num": "INV13", "total": "50.00", "subtotal": "50.00",
            "credit": "0", "type": "product", "status": "Refunded",
        })
        migrator._post_map_fix(invoice_mapper, refunded_without_refund_fields, {
            "id": 13, "status": "Refunded", "total": "50.00", "subtotal": "50.00",
        })
        self.assertEqual(5, refunded_without_refund_fields["status"])
        self.assertEqual(50.0, refunded_without_refund_fields["paid_amount"])
        self.assertIsNone(refunded_without_refund_fields["refund_amount"])
        self.assertIsNone(refunded_without_refund_fields["refunded_at"])
        self.assertIsNone(refunded_without_refund_fields["refund_reason"] if "refund_reason" in refunded_without_refund_fields else None)

    def test_invoice_items_and_account_transactions_mapping(self):
        migrator = self.migrator()
        item_mapper = self.mapper("shd_invoice_items", "invoice_items")
        source_item = {"id": 3, "invoice_id": 77, "description": "云主机月付费用", "type": "product", "amount": "88.50", "due_time": 1767312000}
        item = item_mapper.map_row(source_item)
        migrator._post_map_fix(item_mapper, item, source_item)
        self.assertEqual(77, item["invoice_id"])
        self.assertEqual("云主机月付费用", item["item_name"])
        self.assertEqual(88.5, item["unit_price"])
        self.assertEqual(88.5, item["line_amount"])
        self.assertEqual(1, item["quantity"])
        self.assertEqual("product", item["item_type"])

        invalid_item = item_mapper.map_row({"id": 4, "invoice_id": 0, "description": "bad", "amount": "1.00"})
        migrator._post_map_fix(item_mapper, invalid_item, {"id": 4, "invoice_id": 0})
        self.assertEqual({}, invalid_item)

        accounts_mapper = self.mapper("shd_accounts", "account_transactions")
        credit_source = {"id": 8, "uid": 7, "invoice_id": 0, "description": "管理员充值", "trans_id": "T-8", "amount_in": "50.00", "amount_out": "20.00", "currency": "cny", "create_time": 1767312000, "update_time": 1767312000}
        credit = accounts_mapper.map_row(credit_source)
        migrator._post_map_fix(accounts_mapper, credit, credit_source)
        self.assertEqual(7, credit["user_id"])
        self.assertEqual("legacy", credit["account_type"])
        self.assertEqual("manual_recharge", credit["event_type"])
        self.assertEqual(30.0, credit["change_amount"])
        self.assertEqual("CNY", credit["currency"])
        self.assertEqual("legacy_accounts", credit["origin_type"])
        self.assertEqual("legacy_account", credit["source_type"])

        shd_credit_mapper = self.mapper("shd_credit", "account_transactions")
        first_credit = {"id": 1, "uid": 7, "amount": "100.00", "balance": "100.00", "relid": 0, "description": "add funds", "create_time": 1767225600}
        mapped_first = shd_credit_mapper.map_row(first_credit)
        migrator._post_map_fix(shd_credit_mapper, mapped_first, first_credit)
        self.assertEqual(100.0, mapped_first["change_amount"])
        self.assertEqual(100.0, mapped_first["balance_after"])
        self.assertEqual("manual_recharge", mapped_first["event_type"])
        self.assertEqual("legacy_credit", mapped_first["source_type"])

        second_credit = {"id": 2, "uid": 7, "amount": "-20.00", "balance": "80.00", "relid": 77, "description": "invoice applied", "create_time": 1767312000}
        mapped_second = shd_credit_mapper.map_row(second_credit)
        migrator._post_map_fix(shd_credit_mapper, mapped_second, second_credit)
        self.assertEqual(-20.0, mapped_second["change_amount"])
        self.assertEqual("consume", mapped_second["event_type"])
        self.assertEqual("invoice", mapped_second["source_type"])
        self.assertEqual(80.0, migrator._credit_last_balance[7])

    def test_payments_only_orders_mappers_and_keeps_payment_gateway_whitelist(self):
        only_payments = self.migrator(payments_only=True)
        self.assertTrue(only_payments._ordered_mappers)
        self.assertTrue(all(m.target_table == "payments" for m in only_payments._ordered_mappers))
        regular = self.migrator()
        self.assertTrue(any(m.target_table == "orders" for m in regular._ordered_mappers))
        self.assertTrue(any(m.target_table == "account_transactions" for m in regular._ordered_mappers))

    def test_refunded_source_invoice_maps_payment_refunded_with_metadata_or_skips_conflict(self):
        migrator = self.migrator(payments_only=True)
        payment_mapper = self.mapper("shd_accounts", "payments")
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
        migrator._source_invoice_statuses = {90: "Refunded"}
        migrator._source_invoice_refunds = {
            90: {
                "amount": 10.0,
                "time": migrator_module._ts(1767398400),
                "reason": "用户申请退款",
                "method": "balance",
                "trace_id": "RF-90",
            }
        }
        migrator._target_user_ids = {7}
        migrator._target_invoices = {90: {"user_id": 7, "order_id": 3, "status": 5}}

        mapped = payment_mapper.map_row(source)
        migrator._post_map_fix(payment_mapper, mapped, source)
        self.assertEqual(3, mapped["status"])
        self.assertEqual("MFACC-42", mapped["payment_no"])
        self.assertEqual(3, mapped["order_id"])
        self.assertEqual("Refunded", mapped["callback_raw"]["source_invoice_status"])
        self.assertEqual({
            "refund_method": "balance",
            "refund_method_label": "balance",
            "refund_reason": "用户申请退款",
            "refunded_at": migrator_module._ts(1767398400),
            "refund_amount": 10.0,
            "refund_trace_id": "RF-90",
        }, mapped["callback_raw"]["refund"])

        # 之前迁移成 status=1 的旧记录不能仍当成功且静默跳过退款：应识别为冲突并计数跳过。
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
        conflict_mapped = payment_mapper.map_row(source)
        migrator._post_map_fix(payment_mapper, conflict_mapped, source)
        self.assertEqual({}, conflict_mapped)
        self.assertEqual(1, migrator._payment_skip_reasons.get("幂等支付编号与目标既有记录冲突"))

    def test_relations_fill_invoice_product_service_and_payments_run_after_relations(self):
        migrator = self.migrator()
        fake_conn = FakeConnection()
        migrator.conn = fake_conn
        source_rows = {
            "shd_host": [
                (["id", "orderid", "productid"], [(100, 5, 7)]),
            ],
            "shd_orders": [
                (["id", "invoiceid"], [(5, 50)]),
            ],
        }
        migrator._post_process_relations(source_rows)
        invoice_update = next(
            (sql, params)
            for sql, params in fake_conn.executed
            if "UPDATE `invoices`" in (sql or "")
        )
        self.assertIn("`order_id` = %s", invoice_update[0])
        self.assertIn("`product_id` = %s", invoice_update[0])
        self.assertIn("`service_id` = %s", invoice_update[0])
        self.assertEqual((5, 7, 100, 50), invoice_update[1])
        self.assertTrue(any("UPDATE `orders`" in (sql or "") and params == (100, 7, 5) for sql, params in fake_conn.executed))
        self.assertTrue(any("UPDATE `services`" in (sql or "") and params == (50, 100) for sql, params in fake_conn.executed))

        events: list[str] = []

        class RecordingMigrator(migrator_module.Migrator):
            def __init__(self):
                super().__init__(
                    dump_path=Path(__file__),
                    db_config=migrator_module.DbConfig(),
                    dry_run=False,
                )
                self.conn = fake_conn
                self.events = events

            def _connect(self):
                return fake_conn

            def _load_first_product_group_ids(self):
                pass

            def _migrate_table(self, mapper, batches):
                self.events.append("migrate:" + mapper.target_table)

            def _post_process_relations(self, source_rows):
                self.events.append("relations")

            def _post_process_pricing(self, pricing_batches):
                self.events.append("pricing")

            def _print_summary(self):
                pass

        original_scanner = migrator_module.DumpScanner

        class FakeScanner:
            def __init__(self, path):
                pass

            def pre_scan_create_tables(self):
                return {"shd_orders": ["id", "invoiceid"], "shd_invoices": ["id", "status"], "shd_accounts": ["id", "uid", "invoice_id"]}

            def scan(self, include_tables=None):
                yield "shd_orders", ["id", "invoiceid"], [(5, 50)]
                yield "shd_invoices", ["id", "status"], [(50, "Paid")]
                yield "shd_accounts", ["id", "uid", "invoice_id"], [(42, 7, 50)]

        try:
            migrator_module.DumpScanner = FakeScanner
            self.assertEqual(0, RecordingMigrator().run())
        finally:
            migrator_module.DumpScanner = original_scanner

        self.assertIn("relations", events)
        self.assertIn("migrate:payments", events)
        self.assertLess(events.index("relations"), events.index("migrate:payments"))
        self.assertLess(events.index("migrate:orders"), events.index("relations"))
        self.assertEqual("migrate:payments", events[-1])


class FakeConnection:
    def __init__(self):
        self.executed = []

    def cursor(self, *args, **kwargs):
        return FakeCursor(self)

    def commit(self):
        pass

    def close(self):
        pass


class FakeCursor:
    def __init__(self, connection):
        self.connection = connection

    def __enter__(self):
        return self

    def __exit__(self, exc_type, exc, tb):
        return False

    def execute(self, sql, params=None):
        self.connection.executed.append((sql, params))

    def fetchall(self):
        return []


if __name__ == "__main__":
    unittest.main()
