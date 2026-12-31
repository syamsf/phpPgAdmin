<?php

	/**
	 * Helpers for the SQL editor (js/sqleditor.js): the tags it needs in the
	 * page head, the editor textarea and its buttons, autocompletion data
	 * and a few checks on the SQL text that sql.php needs.
	 *
	 * The textarea is a plain <textarea class="sql-editor"> that still works
	 * when JavaScript is off; js/sqleditor.js turns it into CodeMirror.
	 */
	class SqlEditor {

		// Autocompletion data is capped so huge catalogs don't bloat pages.
		const HINT_MAX_TABLES = 500;
		const HINT_MAX_COLUMNS = 1500;
		const HINT_MAX_SCHEMAS = 200;

		private static $hintCounter = 0;

		/**
		 * Returns the <link>/<script> tags the editor needs, for the $script
		 * parameter of $misc->printHeader().
		 */
		static function head() {
			$base = 'libraries/js/codemirror/';
			$out = '';
			foreach (array('lib/codemirror.css', 'addon/hint/show-hint.css') as $css)
				$out .= "<link rel=\"stylesheet\" href=\"{$base}{$css}\" type=\"text/css\" />\n";
			foreach (array('lib/codemirror.js', 'mode/sql/sql.js', 'addon/edit/matchbrackets.js',
					'addon/display/placeholder.js', 'addon/hint/show-hint.js', 'addon/hint/sql-hint.js') as $js)
				$out .= "<script type=\"text/javascript\" src=\"{$base}{$js}\"></script>\n";
			$out .= "<script type=\"text/javascript\" src=\"js/sqleditor.js\"></script>\n";
			return $out;
		}

		/**
		 * Prints the SQL textarea, plus the autocompletion data for it.
		 * @param $value The SQL to put in the editor
		 * @param $opts Optional settings:
		 *        name      - field name (default 'query')
		 *        rows      - initial height in lines (default 12)
		 *        run       - true if Ctrl+Enter should submit the form (default true)
		 *        hint      - true to add table and column names of the current
		 *                    database for autocompletion (default true)
		 *        autofocus - focus the editor on page load (default false)
		 *        error     - array('line' => n, 'col' => n) to highlight, 1-based
		 *        selection - 'fromLine:fromCh:toLine:toCh' to select after load
		 */
		static function printTextarea($value, $opts = array()) {
			global $lang;

			$name = isset($opts['name']) ? $opts['name'] : 'query';
			$rows = isset($opts['rows']) ? (int) $opts['rows'] : 12;

			$attrs = '';
			if (!isset($opts['run']) || $opts['run'])
				$attrs .= ' data-sql-run="1"';
			if (!empty($opts['autofocus']))
				$attrs .= ' autofocus="autofocus"';
			if (!empty($opts['error']['line'])) {
				$attrs .= ' data-error-line="' . (int) $opts['error']['line'] . '"';
				if (isset($opts['error']['col']))
					$attrs .= ' data-error-col="' . (int) $opts['error']['col'] . '"';
			}
			if (isset($opts['selection']) && preg_match('/^\d+:\d+:\d+:\d+$/', $opts['selection']))
				$attrs .= ' data-selection="' . $opts['selection'] . '"';

			$hint = null;
			if (!isset($opts['hint']) || $opts['hint']) {
				$hint = self::hintData();
				if ($hint !== null) {
					$hintId = 'ppa-sqlhint-' . (++self::$hintCounter);
					$attrs .= " data-sql-hint=\"{$hintId}\""
						. " data-hint-schema=\"" . htmlspecialchars($lang['strhintschema']) . "\""
						. " data-hint-in-schema=\"" . htmlspecialchars($lang['strhintinschema']) . "\"";
				}
			}

			echo "<textarea class=\"sql-editor\" style=\"width:100%;\" rows=\"{$rows}\" cols=\"80\" spellcheck=\"false\" name=\"",
				htmlspecialchars($name), "\"{$attrs}>", htmlspecialchars($value), "</textarea>\n";

			if ($hint !== null) {
				$flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
				if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
				$json = json_encode($hint, $flags);
				if ($json !== false)
					echo "<script type=\"application/json\" id=\"{$hintId}\">{$json}</script>\n";
			}
		}

		/**
		 * Prints the script upload field when uploads are enabled.
		 */
		static function printUpload() {
			global $misc, $lang;

			if (!ini_get('file_uploads')) return;
			// Don't show upload option if max size of uploads is zero
			$max_size = $misc->inisizeToBytes(ini_get('upload_max_filesize'));
			if (is_double($max_size) && $max_size > 0) {
				echo "<p><input type=\"hidden\" name=\"MAX_FILE_SIZE\" value=\"{$max_size}\" />\n";
				echo "<label for=\"script\">{$lang['struploadscript']}</label> <input id=\"script\" name=\"script\" type=\"file\" /></p>\n";
			}
		}

		/**
		 * Prints the "show results in the data grid" checkbox. The hidden
		 * field tells sql.php the box was on the form, so an unticked box
		 * can be remembered as well.
		 */
		static function printPaginate($checked) {
			global $lang;

			echo "<p><input type=\"hidden\" name=\"paginate_shown\" value=\"1\" />",
				"<label for=\"paginate\"><input type=\"checkbox\" id=\"paginate\" name=\"paginate\"",
				($checked ? ' checked="checked"' : ''), " />&nbsp;{$lang['strpaginate']}</label></p>\n";
		}

		/** Whether the data grid box starts ticked: as the user last left it. */
		static function paginateDefault() {
			return isset($_SESSION['sqlpaginate']) ? (bool) $_SESSION['sqlpaginate'] : true;
		}

		/** Remembers the data grid box of a submitted editor form. */
		static function rememberPaginate() {
			if (isset($_POST['paginate_shown']))
				$_SESSION['sqlpaginate'] = isset($_POST['paginate']);
		}

		/** Prints the schema search path field. */
		static function printSearchPath($value) {
			global $misc, $lang;

			echo "<p class=\"sql-search-path\"><label>";
			$misc->printHelp($lang['strsearchpath'], 'pg.schema.search_path');
			echo ": <input type=\"text\" name=\"search_path\" size=\"50\" value=\"", htmlspecialchars($value), "\" /></label></p>\n";
		}

		/**
		 * The editor above query results, the same on both kinds of results
		 * (a plain table from sql.php, the data grid from display.php).
		 * @param $text The SQL to put in the editor
		 * @param $opts search_path, paginate (bool), error, selection
		 */
		static function printResultsForm($text, $opts = array()) {
			global $misc;

			echo "<form action=\"sql.php\" method=\"post\" enctype=\"multipart/form-data\" id=\"sql-editor-form\" class=\"sql-editor-form\">\n";
			echo $misc->form;
			if (isset($_REQUEST['return']))
				echo "<input type=\"hidden\" name=\"return\" value=\"", htmlspecialchars($_REQUEST['return']), "\" />\n";
			self::printSearchPath(isset($opts['search_path']) ? $opts['search_path'] : '');
			self::printTextarea($text, array(
				'rows' => 6,
				'error' => isset($opts['error']) ? $opts['error'] : null,
				'selection' => isset($opts['selection']) ? $opts['selection'] : null,
			));
			self::printPaginate(!empty($opts['paginate']));
			self::printButtons(false);
			echo "</form>\n";
		}

		/**
		 * Prints the Execute / Explain / Explain analyze / Reset buttons.
		 * js/sqleditor.js adds the recent queries menu to this toolbar.
		 * @param $reset Show the reset button
		 */
		static function printButtons($reset = true) {
			global $lang;

			// The recent queries menu shows the same history as the History
			// page (kept in the session), most recent first.
			$recent = array();
			if (isset($_REQUEST['server'], $_REQUEST['database']) && is_string($_REQUEST['server']) && is_string($_REQUEST['database'])
					&& isset($_SESSION['history'][$_REQUEST['server']][$_REQUEST['database']])) {
				foreach (array_reverse($_SESSION['history'][$_REQUEST['server']][$_REQUEST['database']]) as $h) {
					if (strlen($h['query']) <= 20000) $recent[] = $h['query'];
				}
			}
			$historyUrl = '';
			if (isset($_REQUEST['server'], $_REQUEST['database']) && is_string($_REQUEST['server']) && is_string($_REQUEST['database']))
				$historyUrl = 'history.php?' . http_build_query(array('server' => $_REQUEST['server'], 'database' => $_REQUEST['database']), '', '&');

			echo "<div class=\"sql-editor-toolbar\" data-history=\"", htmlspecialchars(json_encode($recent, JSON_INVALID_UTF8_SUBSTITUTE)),
				"\" data-history-url=\"", htmlspecialchars($historyUrl),
				"\" data-label-history-all=\"", htmlspecialchars($lang['strsqlhistoryall']),
				"\" data-label-history=\"", htmlspecialchars($lang['strsqlhistory']),
				"\" data-label-history-empty=\"", htmlspecialchars($lang['strsqlhistoryempty']),
				"\" data-label-history-clear=\"", htmlspecialchars($lang['strsqlhistoryclear']), "\">\n";
			echo "<input type=\"submit\" name=\"execute\" accesskey=\"r\" class=\"sql-editor-execute\" value=\"",
				htmlspecialchars($lang['strexecute']), "\" title=\"", htmlspecialchars($lang['strexecutehint']),
				"\" data-label=\"", htmlspecialchars($lang['strexecute']),
				"\" data-label-selection=\"", htmlspecialchars($lang['strexecuteselection']), "\" />\n";
			echo "<input type=\"submit\" name=\"explain\" class=\"sql-editor-explain\" value=\"",
				htmlspecialchars($lang['strexplain']), "\" title=\"", htmlspecialchars($lang['strexplainhint']), "\" />\n";
			echo "<input type=\"submit\" name=\"explain_analyze\" class=\"sql-editor-explain-analyze\" value=\"",
				htmlspecialchars($lang['strexplainanalyze']), "\" title=\"", htmlspecialchars($lang['strexplainanalyzehint']), "\" />\n";
			if ($reset)
				echo "<input type=\"reset\" accesskey=\"q\" value=\"", htmlspecialchars($lang['strreset']), "\" />\n";
			echo "</div>\n";
		}

		/**
		 * Table, view and column names for autocompletion: those of the
		 * schemas in the search path first, then, if there is room, those of
		 * other non-system schemas (which only complete schema-qualified).
		 * Also the schema names: those in the search path, then the other
		 * non-system ones. Bounded by HINT_MAX_TABLES/HINT_MAX_COLUMNS/
		 * HINT_MAX_SCHEMAS. Errors are swallowed: autocompletion is optional.
		 * @return array('schemas' => array(name, ...),
		 *               'tables' => array of array(schema, name, array(column, ...), in search path 1/0)),
		 *         or null
		 */
		static function hintData() {
			global $data;

			if (!isset($_REQUEST['database']) || !isset($data) || !is_object($data)
					|| empty($data->conn->_connectionID))
				return null;
			$conn = $data->conn->_connectionID;

			// In search path order, so the JS can give unqualified names to
			// the schema PostgreSQL would pick.
			$sql = "SELECT * FROM (
					SELECT c.oid, n.nspname, c.relname,
						(SELECT i FROM pg_catalog.generate_series(1, pg_catalog.array_upper(pg_catalog.current_schemas(false), 1)) AS i
							WHERE (pg_catalog.current_schemas(false))[i] = n.nspname) AS pos
					FROM pg_catalog.pg_class c
						JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
					WHERE c.relkind IN ('r', 'v', 'm', 'f', 'p')
						AND (n.nspname = ANY (pg_catalog.current_schemas(false))
							OR (n.nspname !~ '^pg_' AND n.nspname <> 'information_schema'))
				) AS t
				ORDER BY pos IS NULL, pos, nspname, relname
				LIMIT " . self::HINT_MAX_TABLES;
			$rs = @pg_query($conn, $sql);
			if (!$rs) return null;

			$tables = array();
			$schemas = self::hintSchemas($conn);
			$order = array();
			while (($row = pg_fetch_row($rs)) !== false) {
				$tables[(int) $row[0]] = array($row[1], $row[2], array(), $row[3] === null ? 0 : 1);
				$order[] = '(' . (int) $row[0] . ',' . count($order) . ')';
			}
			pg_free_result($rs);
			if (!$tables) return array('schemas' => $schemas, 'tables' => array());

			// Columns of the first tables first, if they don't all fit
			$sql = "SELECT a.attrelid, a.attname
				FROM pg_catalog.pg_attribute a
					JOIN (VALUES " . implode(',', $order) . ") AS t (relid, ord) ON t.relid = a.attrelid
				WHERE a.attnum > 0 AND NOT a.attisdropped
				ORDER BY t.ord, a.attnum
				LIMIT " . self::HINT_MAX_COLUMNS;
			$rs = @pg_query($conn, $sql);
			if ($rs) {
				while (($row = pg_fetch_row($rs)) !== false)
					$tables[(int) $row[0]][2][] = $row[1];
				pg_free_result($rs);
			}

			return array('schemas' => $schemas, 'tables' => array_values($tables));
		}

		/**
		 * Schema names for autocompletion, search path first. Empty schemas
		 * are included: you may well be about to create something in one.
		 */
		private static function hintSchemas($conn) {
			$sql = "SELECT nspname FROM pg_catalog.pg_namespace
				WHERE nspname = ANY (pg_catalog.current_schemas(false))
					OR (nspname !~ '^pg_' AND nspname <> 'information_schema')
				ORDER BY nspname = ANY (pg_catalog.current_schemas(false)) DESC, nspname
				LIMIT " . self::HINT_MAX_SCHEMAS;
			$rs = @pg_query($conn, $sql);
			if (!$rs) return array();
			$schemas = array();
			while (($row = pg_fetch_row($rs)) !== false) $schemas[] = $row[0];
			pg_free_result($rs);
			return $schemas;
		}

		/**
		 * The prefix to add to a query for the Explain buttons, or '' when
		 * none of them was pressed.
		 */
		static function explainPrefix() {
			global $data;

			if (isset($_POST['explain_analyze'])) {
				// EXPLAIN options in parentheses (and BUFFERS) exist since 9.0
				if (isset($data->major_version) && $data->major_version < 9.0)
					return 'EXPLAIN ANALYZE ';
				return 'EXPLAIN (ANALYZE, BUFFERS) ';
			}
			if (isset($_POST['explain']))
				return 'EXPLAIN ';
			return '';
		}

		/**
		 * Strips trailing semicolons and whitespace, so a prefix like EXPLAIN
		 * applies to the (last) statement and not to an empty one.
		 */
		static function stripTrailingSemicolons($sql) {
			return preg_replace('/[\s;]+$/', '', $sql);
		}

		/**
		 * Returns the first word(s) of every statement in an SQL string,
		 * upper-cased, skipping comments and anything inside quotes.
		 * @return array of strings like 'CREATE TABLE', 'SELECT'
		 */
		static function statementHeads($sql) {
			$heads = array();
			$len = strlen($sql);
			$i = 0;
			$atStart = true;   // no word seen yet in the current statement
			$head = '';        // words collected for the current statement
			$words = 0;
			$depth = 0;        // parenthesis depth, a ';' only ends a statement at 0

			while ($i < $len) {
				$c = $sql[$i];

				if (($skip = self::skipQuoted($sql, $i, $len)) !== null) {
					// A string or quoted name ends the leading keywords, a comment doesn't
					if ($skip[1] == 'quote') $atStart = false;
					$i = $skip[0];
					continue;
				}
				if ($c == '(') { $depth++; $atStart = false; $i++; continue; }
				if ($c == ')') { if ($depth > 0) $depth--; $atStart = false; $i++; continue; }
				if ($c == ';' && $depth == 0) {
					if ($head !== '') $heads[] = $head;
					$head = '';
					$words = 0;
					$atStart = true;
					$i++;
					continue;
				}
				if (ctype_space($c)) { $i++; continue; }

				if (($atStart || $words > 0) && $words < 3 && preg_match('/\G[A-Za-z_]+/', $sql, $m, 0, $i)) {
					$head .= ($head === '' ? '' : ' ') . strtoupper($m[0]);
					$words++;
					$atStart = false;
					$i += strlen($m[0]);
					continue;
				}

				// Anything else ends the leading keywords of this statement
				$words = 3;
				$atStart = false;
				$i++;
			}
			if ($head !== '') $heads[] = $head;

			return $heads;
		}

		/**
		 * Skips a comment, string, quoted name or dollar-quoted string that
		 * starts at $i.
		 * @return array(index after it, 'comment' or 'quote'), or null when
		 *         nothing quoted starts at $i
		 */
		private static function skipQuoted($sql, $i, $len) {
			$c = $sql[$i];
			$next = $i + 1 < $len ? $sql[$i + 1] : '';

			if ($c == '-' && $next == '-') {
				$end = strpos($sql, "\n", $i);
				return array($end === false ? $len : $end + 1, 'comment');
			}
			if ($c == '/' && $next == '*') {
				// Block comments nest in PostgreSQL
				$nest = 1;
				$i += 2;
				while ($i < $len && $nest > 0) {
					if ($sql[$i] == '/' && $i + 1 < $len && $sql[$i + 1] == '*') { $nest++; $i += 2; }
					elseif ($sql[$i] == '*' && $i + 1 < $len && $sql[$i + 1] == '/') { $nest--; $i += 2; }
					else $i++;
				}
				return array($i, 'comment');
			}
			if ($c == "'" || $c == '"') {
				// E'...' strings may contain backslash escapes
				$escapes = $c == "'" && $i > 0 && ($sql[$i - 1] == 'E' || $sql[$i - 1] == 'e');
				$i++;
				while ($i < $len) {
					if ($escapes && $sql[$i] == '\\') { $i += 2; continue; }
					if ($sql[$i] == $c) {
						if ($i + 1 < $len && $sql[$i + 1] == $c) { $i += 2; continue; }
						break;
					}
					$i++;
				}
				return array($i + 1, 'quote');
			}
			if ($c == '$' && preg_match('/\G\$([A-Za-z_][A-Za-z0-9_]*)?\$/', $sql, $m, 0, $i)
					&& ($i == 0 || !preg_match('/[A-Za-z0-9_]/', $sql[$i - 1]))) {
				// Dollar quoting: skip to the matching tag
				$end = strpos($sql, $m[0], $i + strlen($m[0]));
				return array($end === false ? $len : $end + strlen($m[0]), 'quote');
			}
			return null;
		}

		/**
		 * The statements in an SQL string that can destroy a lot at once: a
		 * DELETE or UPDATE without a WHERE of its own (a WHERE in a subquery
		 * doesn't count), TRUNCATE, DROP DATABASE, DROP SCHEMA, DROP OWNED, a
		 * MERGE that changes the rows without a match in its source, and a
		 * DROP, ALTER or REVOKE with CASCADE. sql.php asks before running them.
		 * DELETE and UPDATE count where a statement can start: first in it,
		 * in parentheses (a WITH query), after a WITH list or after EXPLAIN.
		 * Words in comments, strings and function bodies are ignored.
		 * @return array of the statements, whitespace collapsed and cut to
		 *         200 characters, in the order they appear
		 */
		static function unsafeStatements($sql) {
			// Split into statements of tokens: array('w', WORD, depth, offset),
			// array('(', depth outside) and array(')', depth outside).
			$statements = array();
			$tokens = array();
			$len = strlen($sql);
			$i = 0;
			$depth = 0;
			while ($i < $len) {
				if (($skip = self::skipQuoted($sql, $i, $len)) !== null) {
					$i = $skip[0];
					continue;
				}
				$c = $sql[$i];
				if ($c == '(') { $tokens[] = array('(', $depth); $depth++; $i++; continue; }
				if ($c == ')') { if ($depth > 0) $depth--; $tokens[] = array(')', $depth); $i++; continue; }
				if ($c == ';' && $depth == 0) {
					$statements[] = array($tokens, $i);
					$tokens = array();
					$i++;
					continue;
				}
				if (preg_match('/\G[A-Za-z_][A-Za-z0-9_$]*/', $sql, $m, 0, $i)) {
					$tokens[] = array('w', strtoupper($m[0]), $depth, $i);
					$i += strlen($m[0]);
					continue;
				}
				$i++;
			}
			$statements[] = array($tokens, $len);

			$found = array();
			foreach ($statements as $statement) {
				list($tokens, $end) = $statement;
				if (!$tokens || $tokens[0][0] != 'w') continue;
				if (self::isDestructive($tokens)) {
					$text = trim(preg_replace('/\s+/u', ' ', substr($sql, $tokens[0][3], $end - $tokens[0][3])));
					if (mb_strlen($text, 'UTF-8') > 200) $text = mb_substr($text, 0, 200, 'UTF-8') . "\u{2026}";
					$found[] = $text;
				}
			}
			return $found;
		}

		/** True if a statement's tokens (see unsafeStatements) are one of those listed there. */
		private static function isDestructive($tokens) {
			$first = $tokens[0][1];
			if ($first == 'TRUNCATE') return true;

			$n = count($tokens);
			if ($first == 'DROP' && $n > 1 && $tokens[1][0] == 'w' && in_array($tokens[1][1], array('DATABASE', 'SCHEMA', 'OWNED'), true))
				return true;
			if (in_array($first, array('DROP', 'ALTER', 'REVOKE'), true)) {
				for ($k = 1; $k < $n; $k++) {
					// Not a foreign key's ON DELETE CASCADE
					if ($tokens[$k][0] == 'w' && $tokens[$k][1] == 'CASCADE' && !($k > 1 && $tokens[$k - 1][0] == 'w'
							&& in_array($tokens[$k - 1][1], array('DELETE', 'UPDATE'), true)
							&& $tokens[$k - 2][0] == 'w' && $tokens[$k - 2][1] == 'ON'))
						return true;
				}
			}

			// A definition runs nothing yet, nor does a plain EXPLAIN
			$words = array_column($tokens, 1);
			if ($first == 'CREATE') {
				// CREATE TABLE ... AS WITH (DELETE ...) does run
				$what = array_values(array_diff(array_slice($words, 1, 5), array('OR', 'REPLACE', 'CONSTRAINT', 'EVENT')));
				if (in_array($what[0] ?? '', array('RULE', 'FUNCTION', 'PROCEDURE', 'TRIGGER', 'POLICY'), true)) return false;
			}
			if ($first == 'EXPLAIN' && !in_array('ANALYZE', $words, true) && !in_array('ANALYSE', $words, true)) return false;
			// MERGE ... WHEN NOT MATCHED BY SOURCE THEN DELETE (or UPDATE)
			for ($k = 0; $k + 3 < $n; $k++) {
				if ($words[$k] === 'BY' && $words[$k + 1] === 'SOURCE' && $words[$k + 2] === 'THEN' && in_array($words[$k + 3], array('DELETE', 'UPDATE'), true))
					return true;
			}

			for ($k = 0; $k + 1 < $n; $k++) {
				if ($tokens[$k][0] != 'w') continue;
				$update = $tokens[$k][1] == 'UPDATE';
				if (!$update && ($tokens[$k][1] != 'DELETE' || $tokens[$k + 1][0] != 'w' || $tokens[$k + 1][1] != 'FROM'))
					continue;
				// Only where a statement can start (not a column named delete)
				$prev = $k > 0 ? $tokens[$k - 1] : null;
				if ($prev !== null && $prev[0] == 'w' && !in_array($prev[1], array('EXPLAIN', 'ANALYZE', 'ANALYSE', 'VERBOSE'), true))
					continue;
				// Look for a WHERE at the statement's own level, up to the
				// parenthesis that closes it or the end. An UPDATE has a SET
				// there too, or it is something else.
				$level = $tokens[$k][2];
				$where = false;
				$set = !$update;
				for ($j = $k + 1; $j < $n; $j++) {
					if ($tokens[$j][0] == ')' && $tokens[$j][1] < $level) break;
					if ($tokens[$j][0] == 'w' && $tokens[$j][1] == 'SET' && $tokens[$j][2] == $level) $set = true;
					if ($tokens[$j][0] == 'w' && $tokens[$j][1] == 'WHERE' && $tokens[$j][2] == $level) {
						$where = true;
						break;
					}
				}
				if ($set && !$where) return true;
			}
			return false;
		}

		/**
		 * True if any statement in the SQL can change the schema, so the
		 * browser tree should be reloaded.
		 */
		static function changesSchema($sql) {
			foreach (self::statementHeads($sql) as $head) {
				if (preg_match('/^(CREATE|ALTER|DROP|COMMENT|GRANT|REVOKE|SECURITY LABEL|IMPORT FOREIGN SCHEMA)\b/', $head))
					return true;
			}
			return false;
		}

		/**
		 * Finds where a PostgreSQL error points, from the "LINE n: ..." and
		 * caret lines libpq adds to the message.
		 * @return array('line' => n, 'col' => n or null), 1-based, or null
		 */
		static function errorPosition($message) {
			if (!preg_match('/^(LINE (\d+): )(.*)\n( *)\^/m', $message, $m))
				return null;
			$col = null;
			// Long lines are cut and start with "...", then the column is unknown
			if (substr($m[3], 0, 3) != '...')
				$col = strlen($m[4]) - strlen($m[1]) + 1;
			return array('line' => (int) $m[2], 'col' => ($col !== null && $col > 0) ? $col : null);
		}
	}
?>
