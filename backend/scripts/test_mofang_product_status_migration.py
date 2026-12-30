import importlib.util
import sys
import unittest
from pathlib import Path


SCRIPT_PATH = Path(__file__).with_name("mofang_to_turaidc_migrator.py")
SPEC = importlib.util.spec_from_file_location("mofang_migrator_product_status", SCRIPT_PATH)
assert SPEC and SPEC.loader
migrator_module = importlib.util.module_from_spec(SPEC)
sys.modules[SPEC.name] = migrator_module
SPEC.loader.exec_module(migrator_module)


def product_mapper():
    mappers = [m for m in migrator_module.MAPPERS if m.source_table == "shd_products"]
    assert len(mappers) == 1
    return mappers[0]


def source_row(**overrides):
    row = {"id": 1, "gid": 5, "name": "测试商品", "retired": 0, "hidden": 0, "qty": 0, "order": 0}
    row.update(overrides)
    return row


class MofangProductStatusMigrationTest(unittest.TestCase):
    def test_visible_product_is_on_sale(self):
        self.assertEqual(1, product_mapper().map_row(source_row())["status"])

    def test_hidden_product_is_not_on_sale(self):
        self.assertEqual(0, product_mapper().map_row(source_row(hidden=1))["status"])

    def test_retired_product_is_not_on_sale(self):
        self.assertEqual(0, product_mapper().map_row(source_row(retired=1))["status"])

    def test_hidden_and_retired_product_is_not_on_sale(self):
        self.assertEqual(0, product_mapper().map_row(source_row(hidden=1, retired=1))["status"])

    def test_string_flags_from_dump_are_handled(self):
        mapper = product_mapper()
        self.assertEqual(0, mapper.map_row(source_row(hidden="1"))["status"])
        self.assertEqual(1, mapper.map_row(source_row(hidden="0", retired="0"))["status"])

    def test_missing_flags_default_to_on_sale(self):
        row = source_row()
        del row["hidden"]
        del row["retired"]
        self.assertEqual(1, product_mapper().map_row(row)["status"])

    def test_row_fn_does_not_change_other_mappers(self):
        group_mappers = [m for m in migrator_module.MAPPERS if m.source_table == "shd_product_groups"]
        self.assertEqual(1, len(group_mappers))
        self.assertEqual(0, group_mappers[0].map_row({"id": 3, "gid": 1, "name": "x", "hidden": 1})["is_visible"])
        self.assertEqual(1, group_mappers[0].map_row({"id": 3, "gid": 1, "name": "x", "hidden": 0})["is_visible"])


if __name__ == "__main__":
    unittest.main()
