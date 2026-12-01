import json
import os
from contextlib import closing
from pathlib import Path
import sqlite3
import subprocess
import tempfile
import unittest


ADMIN_PAGE = Path(__file__).resolve().parents[1] / "src" / "admin" / "bx_modified_ticker.php"

# Run the real POST handler against an isolated SQLite database. Only the
# MySQL-specific locking and upsert syntax is adapted by the query stub.
PHP_RUNNER = r"""
$db = new PDO('sqlite:' . getenv('TICKER_TEST_DB'));
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('PRAGMA foreign_keys = ON');
define('TABLE_LANGUAGES', 'languages');
define('TABLE_CONFIGURATION', 'configuration');
function xtc_db_input($value) {
  global $db;
  return substr($db->quote((string)$value), 1, -1);
}
function xtc_db_query($query) {
  global $db;
  $query = str_replace(' FOR UPDATE', '', $query);
  $query = str_replace('now()', 'CURRENT_TIMESTAMP', $query);
  $query = preg_replace(
    '/ON DUPLICATE KEY UPDATE (\w+) = VALUES\(\1\)/i',
    'ON CONFLICT DO UPDATE SET $1 = excluded.$1',
    $query
  );
  try {
    return $db->query($query);
  } catch (PDOException $e) {
    return false;
  }
}
function xtc_db_fetch_array(&$result) { return $result->fetch(PDO::FETCH_ASSOC); }
function xtc_db_insert_id() { global $db; return $db->lastInsertId(); }
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['bx_ticker_action' => 'save', 'bx_ticker_payload' => getenv('TICKER_TEST_PAYLOAD')];
$source = file_get_contents(getenv('TICKER_TEST_PAGE'));
$source = str_replace("require ('includes/application_top.php');", '', $source);
eval('?>' . $source);
"""


def item(item_id, text):
    return {
        "id": item_id,
        "active": True,
        "link": "",
        "target": "_self",
        "from": "",
        "to": "",
        "text": {"de": text, "en": "English " + text},
    }


class TickerSaveTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.db_path = Path(self.temp.name) / "ticker.sqlite"
        with closing(sqlite3.connect(self.db_path)) as db:
            db.executescript("""
                PRAGMA foreign_keys = ON;
                CREATE TABLE languages (languages_id INTEGER PRIMARY KEY, name TEXT, code TEXT, status INTEGER, status_admin INTEGER, sort_order INTEGER);
                INSERT INTO languages VALUES (1, 'Deutsch', 'de', 1, 1, 1), (2, 'English', 'en', 1, 1, 2);
                CREATE TABLE configuration (configuration_key TEXT PRIMARY KEY, configuration_value TEXT, last_modified TEXT);
                CREATE TABLE bx_ticker_label (bx_ticker_language_id INTEGER PRIMARY KEY, bx_ticker_label TEXT);
                INSERT INTO bx_ticker_label VALUES (1, 'Aktuell'), (2, 'Live');
                CREATE TABLE bx_ticker_items (
                    bx_ticker_items_id INTEGER PRIMARY KEY AUTOINCREMENT,
                    bx_ticker_sort_order INTEGER, bx_ticker_status INTEGER, bx_ticker_link TEXT,
                    bx_ticker_link_target TEXT, bx_ticker_date_from TEXT, bx_ticker_date_to TEXT,
                    bx_ticker_date_added TEXT DEFAULT CURRENT_TIMESTAMP
                );
                INSERT INTO bx_ticker_items (bx_ticker_items_id, bx_ticker_sort_order, bx_ticker_status, bx_ticker_link, bx_ticker_link_target, bx_ticker_date_added)
                    VALUES (10, 1, 1, '', '_self', '2020-01-01'), (20, 2, 1, '', '_self', '2020-01-02');
                CREATE TABLE bx_ticker_items_description (
                    bx_ticker_items_id INTEGER, bx_ticker_language_id INTEGER, bx_ticker_text TEXT,
                    PRIMARY KEY (bx_ticker_items_id, bx_ticker_language_id),
                    FOREIGN KEY (bx_ticker_items_id) REFERENCES bx_ticker_items ON DELETE CASCADE
                );
                INSERT INTO bx_ticker_items_description VALUES (10, 1, 'Alt'), (10, 3, 'Inactive language'), (20, 1, 'Removed');
                CREATE TABLE external_reference (item_id INTEGER REFERENCES bx_ticker_items ON DELETE RESTRICT);
                INSERT INTO external_reference VALUES (10);
            """)

    def save(self, items):
        env = os.environ.copy()
        env.update({
            "TICKER_TEST_DB": str(self.db_path),
            "TICKER_TEST_PAGE": str(ADMIN_PAGE),
            "TICKER_TEST_PAYLOAD": json.dumps({
                "configuration": {}, "label": {"de": "Aktuell", "en": "Live"},
                "bx_ticker_items": items,
            }),
        })
        result = subprocess.run(["php", "-d", "display_errors=0", "-r", PHP_RUNNER], env=env, capture_output=True, text=True, check=True)
        return json.loads(result.stdout)

    def rows(self, query):
        with closing(sqlite3.connect(self.db_path)) as db:
            return db.execute(query).fetchall()

    def test_existing_new_deleted_reordered_and_repeated_save(self):
        entries = [item(10, "Änderung"), item(None, "Neu")]
        first = self.save(entries)
        self.assertTrue(first["success"], first)
        self.assertEqual(first["item_ids"], [10, 21])
        self.assertEqual(self.rows("SELECT bx_ticker_items_id, bx_ticker_sort_order FROM bx_ticker_items ORDER BY bx_ticker_sort_order"),
                         [(10, 1), (21, 2)])
        self.assertEqual(self.rows("SELECT bx_ticker_date_added FROM bx_ticker_items WHERE bx_ticker_items_id = 10"), [("2020-01-01",)])
        self.assertEqual(self.rows("SELECT bx_ticker_text FROM bx_ticker_items_description WHERE bx_ticker_items_id = 10 ORDER BY bx_ticker_language_id"),
                         [("Änderung",), ("English Änderung",), ("Inactive language",)])
        self.assertEqual(self.rows("SELECT item_id FROM external_reference"), [(10,)])
        entries[1]["id"] = 21
        second = self.save(entries[::-1])
        self.assertEqual(second["item_ids"], [21, 10])
        self.assertEqual(self.rows("SELECT bx_ticker_items_id FROM bx_ticker_items ORDER BY bx_ticker_sort_order"), [(21,), (10,)])
        self.assertEqual(self.rows("SELECT seq FROM sqlite_sequence WHERE name = 'bx_ticker_items'"), [(21,)])

    def test_rejects_bad_ids_and_oversized_payload_without_changes(self):
        for entries in ([item(10, "a"), item(10, "b")], [item(99, "a")],
                        [item("10", "a")], [{"text": {}}], [item(None, "a")] * 101):
            with self.subTest(entries=entries[:2]):
                self.assertFalse(self.save(entries)["success"])
                self.assertEqual(self.rows("SELECT bx_ticker_items_id FROM bx_ticker_items ORDER BY bx_ticker_items_id"), [(10,), (20,)])

    def test_delete_blocked_by_external_reference_rolls_back(self):
        response = self.save([item(20, "Changed")])
        self.assertFalse(response["success"])
        self.assertEqual(response["message"], "database_error")
        self.assertEqual(self.rows("SELECT bx_ticker_items_id FROM bx_ticker_items ORDER BY bx_ticker_items_id"), [(10,), (20,)])
        self.assertEqual(self.rows("SELECT bx_ticker_text FROM bx_ticker_items_description WHERE bx_ticker_items_id = 20"), [("Removed",)])

    def test_limit_and_empty_list(self):
        response = self.save([item(10, "Keep")] + [item(None, "New")] * 99)
        self.assertTrue(response["success"], response)
        self.assertEqual(len(response["item_ids"]), 100)
        with closing(sqlite3.connect(self.db_path)) as db:
            db.execute("DELETE FROM external_reference")
            db.commit()
        response = self.save([])
        self.assertTrue(response["success"], response)
        self.assertEqual(response["item_ids"], [])
        self.assertEqual(self.rows("SELECT bx_ticker_items_id FROM bx_ticker_items"), [])
        self.assertEqual(self.rows("SELECT bx_ticker_items_id FROM bx_ticker_items_description"), [])


if __name__ == "__main__":
    unittest.main()
