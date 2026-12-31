<?php

/**
 * What a drop or a delete takes with it, for the confirmation pages: the
 * partitions and dependent objects a DROP removes, and the rows of other
 * tables that go when rows are deleted (ON DELETE CASCADE and the like).
 *
 * Read from the system catalogs only. Nothing is locked or counted, so it
 * is safe on a busy server; row counts are the planner's estimates.
 * On servers older than 9.3 (no LATERAL) nothing is known, and the pages
 * ask as they always did.
 */
class Consequences {
	/** Lines shown before "and N more" */
	const MAX_LINES = 10;

	// The lookups. Each prints for one object that is about to be dropped;
	// names are of objects in the current schema unless said otherwise.

	/** A table, view, sequence or index */
	static function printDropRelation($name) {
		self::printDrop("SELECT 'pg_catalog.pg_class'::regclass::oid, c.oid, 0
			FROM pg_catalog.pg_class c WHERE c.relname = " . self::literal($name) . " AND c.relnamespace = " . self::schemaOid());
	}

	/** With the same column of the partitions and child tables that got it from here */
	static function printDropColumn($table, $column) {
		global $data, $lang;

		$name = self::literal($column);
		$gone = self::goneWith($table, "SELECT a.attrelid AS relid, a.attnum::int AS id, a.attinhcount AS parents, a.attislocal AS own
			FROM pg_catalog.pg_attribute a WHERE a.attname = {$name} AND a.attnum > 0 AND NOT a.attisdropped AND a.attrelid IN ");
		if (!$gone) {
			self::printUnknown();
			return;
		}
		$start = array();
		foreach ($gone as $row) $start[] = "SELECT 'pg_catalog.pg_class'::regclass::oid AS classid, {$row['relid']}::oid AS objid, {$row['id']} AS objsubid";
		$start = implode(' UNION ALL ', $start);

		$refused = "SELECT CASE WHEN a.attinhcount > 0 THEN " . self::literal($lang['strdropinherited']) . " END AS reason
			FROM pg_catalog.pg_attribute a WHERE a.attrelid = {$gone[0]['relid']}::oid AND a.attnum = {$gone[0]['id']}";
		if ($data->major_version >= 10)
			$refused = "SELECT COALESCE(({$refused}), (SELECT " . self::literal($lang['strdroppartitionkey']) . "::text
				FROM ({$start}) s JOIN pg_catalog.pg_partitioned_table p ON p.partrelid = s.objid
				WHERE s.objsubid = ANY (p.partattrs::int2[]) LIMIT 1)) AS reason";
		self::printDrop($start, array('refused' => $refused, 'also' => array_slice($gone, 1), 'alsoText' => $lang['strdropcolumnchildren']));
	}

	static function printDropSchema($schema) {
		global $lang;
		self::printDrop("SELECT 'pg_catalog.pg_namespace'::regclass::oid, n.oid, 0
			FROM pg_catalog.pg_namespace n WHERE n.nspname = " . self::literal($schema), array('schema' => $schema,
				'cascadeText' => $lang['strdropschemacascade'], 'noneText' => $lang['strdropschemaempty']));
	}

	/** A type or domain */
	static function printDropType($name) {
		self::printDrop("SELECT 'pg_catalog.pg_type'::regclass::oid, t.oid, 0
			FROM pg_catalog.pg_type t WHERE t.typname = " . self::literal($name) . " AND t.typnamespace = " . self::schemaOid());
	}

	/** A constraint of a table, or of a domain */
	static function printDropConstraint($name, $of, $domain = false) {
		global $lang;

		$where = "k.conname = " . self::literal($name) . ($domain
			? " AND k.contypid = (SELECT t.oid FROM pg_catalog.pg_type t WHERE t.typname = " . self::literal($of) . " AND t.typnamespace = " . self::schemaOid() . ")"
			: " AND k.conrelid = (SELECT c.oid FROM pg_catalog.pg_class c WHERE c.relname = " . self::literal($of) . " AND c.relnamespace = " . self::schemaOid() . ")");
		$options = array();
		if (!$domain) {
			$refused = "CASE WHEN k.coninhcount > 0 THEN " . self::literal($lang['strdropinherited']) . "
				WHEN k.contype = 'n' AND EXISTS (SELECT 1 FROM pg_catalog.pg_constraint pk
					WHERE pk.conrelid = k.conrelid AND pk.contype = 'p' AND pk.conkey @> k.conkey) THEN " . self::literal($lang['strdropnotnullkey']) . " END";
			$options['refused'] = "SELECT {$refused} AS reason FROM pg_catalog.pg_constraint k WHERE {$where}";
			// A CHECK goes from the partitions and child tables that got it from here
			$gone = self::goneWith($of, "SELECT k.conrelid AS relid, k.oid AS id, k.coninhcount AS parents, k.conislocal AS own
				FROM pg_catalog.pg_constraint k WHERE k.conname = " . self::literal($name) . " AND k.contype IN ('c', 'n') AND k.conrelid IN ");
			$options['also'] = $gone === null ? null : array_slice($gone, 1);
			$options['alsoText'] = $lang['strdropconstraintchildren'];
		}
		self::printDrop("SELECT 'pg_catalog.pg_constraint'::regclass::oid, k.oid, 0
			FROM pg_catalog.pg_constraint k WHERE {$where}", $options);
	}

	/**
	 * Where a column or constraint goes when a table loses it: the table
	 * and, at any depth, the partitions and child tables that have it from
	 * parents that all lose it and don't have it on their own as well.
	 * pg_depend doesn't know about these.
	 * @param $select SQL that ends in "IN": it selects relid, id, parents (how
	 *        many it is inherited from) and own, for a list of tables
	 * @return Rows of $select with 'name', the table itself first; an empty
	 *         array when it hasn't got it, null when unknown
	 */
	private static function goneWith($table, $select) {
		if (!self::known()) return array();
		$tree = "(WITH RECURSIVE tree(relid) AS (
				SELECT c.oid FROM pg_catalog.pg_class c WHERE c.relname = " . self::literal($table) . " AND c.relnamespace = " . self::schemaOid() . "
				UNION SELECT i.inhrelid FROM pg_catalog.pg_inherits i JOIN tree ON i.inhparent = tree.relid)
			SELECT relid FROM tree)";
		$rows = self::select("SELECT x.*, x.relid::regclass::text AS name, x.relid = (SELECT c.oid FROM pg_catalog.pg_class c
				WHERE c.relname = " . self::literal($table) . " AND c.relnamespace = " . self::schemaOid() . ") AS first
			FROM ({$select} {$tree}) x ORDER BY 6 DESC, 5");
		$edges = self::select("SELECT inhparent, inhrelid FROM pg_catalog.pg_inherits WHERE inhparent IN {$tree}");
		if ($rows === null || $edges === null) return null;
		if (!$rows || $rows[0]['first'] !== 't') return array();

		$have = $children = array();
		foreach ($rows as $row) $have[$row['relid']] = $row;
		foreach ($edges as $edge) $children[$edge['inhparent']][] = $edge['inhrelid'];
		$gone = array($rows[0]['relid'] => $rows[0]);
		for ($queue = array($rows[0]['relid']); $queue; ) {
			foreach ($children[array_shift($queue)] ?? array() as $child) {
				if (!isset($have[$child]) || isset($gone[$child]) || --$have[$child]['parents'] > 0 || $have[$child]['own'] === 't') continue;
				$gone[$child] = $have[$child];
				$queue[] = $child;
			}
		}
		return array_values($gone);
	}

	/** By the names in the list of aggregates, see Postgres::getAggregateOid() */
	static function printDropAggregate($name, $type) {
		global $data;
		$oid = $data->getAggregateOid($name, $type);
		if ($oid === null) self::printUnknown();
		else self::printDropOid('pg_proc', $oid);
	}

	/** A trigger or rule of a table or view */
	static function printDropOnRelation($catalog, $name, $relation) {
		list($c_name, $c_rel) = $catalog === 'pg_trigger' ? array('tgname', 'tgrelid') : array('rulename', 'ev_class');
		self::printDrop("SELECT 'pg_catalog.{$catalog}'::regclass::oid, o.oid, 0
			FROM pg_catalog.{$catalog} o JOIN pg_catalog.pg_class c ON c.oid = o.{$c_rel}
			WHERE o.{$c_name} = " . self::literal($name) . " AND c.relname = " . self::literal($relation) . " AND c.relnamespace = " . self::schemaOid());
	}

	/** A text search configuration ('cfg') or dictionary ('dict') */
	static function printDropFts($what, $name) {
		$catalog = $what === 'cfg' ? 'pg_ts_config' : 'pg_ts_dict';
		self::printDrop("SELECT 'pg_catalog.{$catalog}'::regclass::oid, o.oid, 0
			FROM pg_catalog.{$catalog} o WHERE o.{$what}name = " . self::literal($name) . " AND o.{$what}namespace = " . self::schemaOid());
	}

	/** An object known by oid: a function ('pg_proc') or operator ('pg_operator') */
	static function printDropOid($catalog, $oid) {
		if (!is_scalar($oid) || !preg_match('/^\d+$/', (string) $oid)) return;
		self::printDrop("SELECT 'pg_catalog.{$catalog}'::regclass::oid, {$oid}::oid, 0");
	}

	static function printDropDatabase($database) {
		global $data, $lang;

		$size = !self::known() ? '' : $data->selectField("SELECT CASE WHEN pg_catalog.has_database_privilege(d.oid, 'CONNECT')
				THEN pg_catalog.pg_size_pretty(pg_catalog.pg_database_size(d.oid)) END AS size
			FROM pg_catalog.pg_database d WHERE d.datname = " . self::literal($database), 'size');
		$size = is_string($size) && $size !== '' ? " ({$size})" : '';
		echo "<p>", sprintf(htmlspecialchars($lang['strdropdatabaseall']), htmlspecialchars($size)), "</p>\n";
	}

	/**
	 * What goes with the rows of a table
	 * @param $all True when every row goes (Empty), false for a single row
	 */
	static function printDelete($table, $all) {
		global $lang;

		$found = array('p' => array(), 'c' => array(), 'n' => array(), 'd' => array());
		if (!self::known()) return;
		$effects = self::deleteEffects($table);
		if ($effects === null) {
			self::printUnknown();
			return;
		}
		foreach ($effects as $row) {
			$own = $row['own'] === 't';
			// Emptying the table: that its own rows go is no news
			if ($all && $own) continue;
			// One row doesn't take a partition's other rows
			if (!$all && $row['effect'] === 'p') continue;
			$line = $row['name'];
			if ($all) $line .= self::rows($row['reltuples'], $lang['strrowsinall']);
			$found[$row['effect']][] = $line;
		}
		self::printList($all ? $lang['stremptychildren'] : '', $found['p']);
		self::printList($all ? $lang['stremptycascade'] : $lang['strdeletecascade'], $found['c']);
		self::printList($all ? $lang['stremptysetnull'] : $lang['strdeletesetnull'], $found['n']);
		self::printList($all ? $lang['stremptysetdefault'] : $lang['strdeletesetdefault'], $found['d']);
	}

	/**
	 * The tables that lose or change rows when rows of a table are deleted
	 * @return Rows with 'name' (schema.table), 'reltuples' (null: unknown),
	 *         'own' ('t': the table itself, through a key to itself) and
	 *         'effect': 'p' partition or child table, 'c' rows deleted by
	 *         ON DELETE CASCADE, 'n' key set to NULL, 'd' set to its default.
	 *         A table can be there twice, with different keys. Null: unknown
	 */
	static function deleteEffects($table) {
		return self::select("WITH RECURSIVE start AS (
				SELECT c.oid FROM pg_catalog.pg_class c
				WHERE c.relname = " . self::literal($table) . " AND c.relnamespace = " . self::schemaOid() . "
			), hit(relid, effect) AS (
				SELECT oid, 'x'::text FROM start
				UNION
				SELECT k.relid, k.effect FROM hit JOIN LATERAL (
					SELECT i.inhrelid AS relid, CASE WHEN hit.effect = 'c' THEN 'c' ELSE 'p' END AS effect
					FROM pg_catalog.pg_inherits i WHERE i.inhparent = hit.relid
						-- A key deletes from ONLY its table, so not from child
						-- tables; the rows of a partitioned one are in its partitions
						AND (hit.effect <> 'c' OR EXISTS (SELECT 1 FROM pg_catalog.pg_class pc
							WHERE pc.oid = hit.relid AND pc.relkind = 'p'))
					UNION ALL
					SELECT f.conrelid, f.confdeltype::text
					FROM pg_catalog.pg_constraint f
					WHERE f.contype = 'f' AND f.confrelid = hit.relid AND f.confdeltype IN ('c', 'n', 'd')
				) k ON true
				WHERE hit.effect IN ('x', 'p', 'c')
			)
			SELECT n.nspname || '.' || c.relname AS name, h.effect, c.oid IN (SELECT oid FROM start) AS own,
				CASE WHEN c.reltuples > 0 THEN c.reltuples::bigint END AS reltuples
			FROM hit h
			JOIN pg_catalog.pg_class c ON c.oid = h.relid
			JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
			WHERE h.effect <> 'x'
				-- Foreign ones have a warning of their own, see printForeignNote()
				AND NOT (h.effect = 'p' AND c.relkind = 'f')
				-- A partition has copies of its table's keys: name the table only
				AND NOT (h.effect <> 'p' AND EXISTS (
					SELECT 1 FROM pg_catalog.pg_inherits i
					JOIN pg_catalog.pg_class pc ON pc.oid = i.inhparent AND pc.relkind = 'p'
					JOIN hit h2 ON h2.relid = i.inhparent AND h2.effect = h.effect
					WHERE i.inhrelid = h.relid))
			ORDER BY 1");
	}

	/**
	 * What a DROP removes besides the object itself
	 * @param $start SQL that selects the object as in pg_depend: classid, objid, objsubid
	 * @return Rows with 'descr' (as PostgreSQL describes the object), 'kind'
	 *         ('table', 'view' or 'other'), 'reltuples' (null: unknown) and
	 *         'cascade' ('t': only goes with CASCADE; else it goes anyway) and
	 *         'outside' ('t': not in $schema, when given). Null: unknown
	 */
	static function dropEffects($start, $schema = null) {
		global $data;

		// Where an object is: its table's schema, else its own (none: an extension, say)
		$outside = $schema === null ? 'false' : "COALESCE((SELECT o.relnamespace FROM pg_catalog.pg_class o WHERE o.oid = p.owner),
				p.relnamespace, (SELECT oid FROM pg_catalog.pg_namespace WHERE nspname =
					(pg_catalog.pg_identify_object(p.classid, p.objid, p.objsubid)).schema), 0)
			<> (SELECT oid FROM pg_catalog.pg_namespace WHERE nspname = " . self::literal($schema) . ")";
		$owners = ($data->major_version < 9.5 ? '' : "WHEN 'pg_catalog.pg_policy'::regclass THEN
							(SELECT polrelid FROM pg_catalog.pg_policy WHERE oid = g.objid)")
			. ($data->major_version < 10 ? '' : " WHEN 'pg_catalog.pg_publication_rel'::regclass THEN
							(SELECT prrelid FROM pg_catalog.pg_publication_rel WHERE oid = g.objid)");
		// The copies a partitioned table's key has: PostgreSQL 11+
		$copies = $data->major_version < 11 ? '' : "AND NOT (p.classid = 'pg_catalog.pg_constraint'::regclass AND EXISTS (
					SELECT 1 FROM pg_catalog.pg_constraint k JOIN gone g ON g.classid = p.classid AND g.objid = k.conparentid
					WHERE k.oid = p.objid AND k.conparentid <> 0))";
		return self::select("WITH RECURSIVE start(classid, objid, objsubid) AS ({$start}),
			dep(classid, objid, objsubid, cascade) AS (
				SELECT classid, objid, objsubid, false FROM start
				UNION
				SELECT x.classid, x.objid, x.objsubid, dep.cascade OR x.cascade
				FROM dep JOIN LATERAL (
					SELECT d.classid, d.objid, d.objsubid, d.deptype = 'n' AS cascade
					FROM pg_catalog.pg_depend d
					WHERE d.refclassid = dep.classid AND d.refobjid = dep.objid
						AND (dep.objsubid = 0 OR d.refobjsubid = dep.objsubid) AND d.deptype <> 'p'
					UNION ALL
					-- Part of something else (a view's rule, an extension's
					-- function): that goes as a whole
					SELECT d.refclassid, d.refobjid, d.refobjsubid, false
					FROM pg_catalog.pg_depend d
					WHERE d.classid = dep.classid AND d.objid = dep.objid AND d.objsubid = dep.objsubid
						AND d.deptype IN ('i', 'e')
				) x ON true
			),
			gone AS (
				SELECT classid, objid, objsubid, bool_and(cascade) AS cascade
				FROM dep GROUP BY classid, objid, objsubid
			),
			-- The table (or type) an object is part of, if any
			part AS (
				SELECT g.*, c.relkind, c.reltuples, c.relnamespace,
					CASE g.classid
						WHEN 'pg_catalog.pg_class'::regclass THEN CASE WHEN g.objsubid <> 0 THEN g.objid
							WHEN c.relkind IN ('i', 'I') THEN (SELECT indrelid FROM pg_catalog.pg_index WHERE indexrelid = g.objid)
							WHEN c.relkind = 'S' THEN (SELECT o.refobjid FROM pg_catalog.pg_depend o
								WHERE o.classid = g.classid AND o.objid = g.objid AND o.objsubid = 0
									AND o.refclassid = 'pg_catalog.pg_class'::regclass AND o.deptype IN ('a', 'i') LIMIT 1) END
						WHEN 'pg_catalog.pg_constraint'::regclass THEN (SELECT CASE WHEN conrelid <> 0 THEN conrelid ELSE contypid END
							FROM pg_catalog.pg_constraint WHERE oid = g.objid)
						WHEN 'pg_catalog.pg_trigger'::regclass THEN (SELECT tgrelid FROM pg_catalog.pg_trigger WHERE oid = g.objid)
						WHEN 'pg_catalog.pg_attrdef'::regclass THEN (SELECT adrelid FROM pg_catalog.pg_attrdef WHERE oid = g.objid)
						{$owners}
						WHEN 'pg_catalog.pg_rewrite'::regclass THEN (SELECT ev_class FROM pg_catalog.pg_rewrite WHERE oid = g.objid)
					END AS owner
				FROM gone g
				LEFT JOIN pg_catalog.pg_class c ON g.classid = 'pg_catalog.pg_class'::regclass AND c.oid = g.objid
			)
			SELECT pg_catalog.pg_describe_object(p.classid, p.objid, p.objsubid) AS descr, p.cascade, {$outside} AS outside,
				CASE WHEN p.objsubid = 0 AND p.relkind IN ('r', 'p', 'f') THEN 'table'
					WHEN p.objsubid = 0 AND p.relkind IN ('v', 'm') THEN 'view' ELSE 'other' END AS kind,
				CASE WHEN p.objsubid = 0 AND p.relkind IN ('r', 'p', 'm') AND p.reltuples > 0
					THEN p.reltuples::bigint END AS reltuples
			FROM part p
			WHERE NOT EXISTS (SELECT 1 FROM start s WHERE s.classid = p.classid AND s.objid = p.objid AND s.objsubid = p.objsubid)
				-- Goes with its table or type, which is listed
				AND NOT EXISTS (SELECT 1 FROM gone g WHERE g.objid = p.owner AND g.objsubid = 0
					AND g.classid IN ('pg_catalog.pg_class'::regclass, 'pg_catalog.pg_type'::regclass))
				-- TOAST tables, the relation behind a composite type, row and array types
				AND (p.relkind IS NULL OR p.objsubid <> 0 OR p.relkind NOT IN ('t', 'c'))
				AND NOT (p.classid = 'pg_catalog.pg_type'::regclass AND EXISTS (
					SELECT 1 FROM pg_catalog.pg_type t WHERE t.oid = p.objid AND (EXISTS (SELECT 1 FROM pg_catalog.pg_type e WHERE e.oid = t.typelem AND e.typarray = t.oid)
						OR EXISTS (SELECT 1 FROM pg_catalog.pg_class c WHERE c.oid = t.typrelid AND c.relkind <> 'c'))))
				-- The triggers behind a foreign key
				AND NOT (p.classid = 'pg_catalog.pg_trigger'::regclass AND EXISTS (
					SELECT 1 FROM pg_catalog.pg_trigger t WHERE t.oid = p.objid AND t.tgisinternal))
				-- The entries of an operator family that goes
				AND NOT (p.classid = 'pg_catalog.pg_amop'::regclass AND EXISTS (SELECT 1 FROM pg_catalog.pg_amop m
					JOIN gone g ON g.classid = 'pg_catalog.pg_opfamily'::regclass AND g.objid = m.amopfamily WHERE m.oid = p.objid))
				AND NOT (p.classid = 'pg_catalog.pg_amproc'::regclass AND EXISTS (SELECT 1 FROM pg_catalog.pg_amproc m
					JOIN gone g ON g.classid = 'pg_catalog.pg_opfamily'::regclass AND g.objid = m.amprocfamily WHERE m.oid = p.objid))
				{$copies}
				-- What an extension brought goes with the extension
				AND NOT EXISTS (SELECT 1 FROM pg_catalog.pg_depend e JOIN gone g ON g.classid = e.refclassid AND g.objid = e.refobjid
					WHERE e.classid = p.classid AND e.objid = p.objid AND e.deptype = 'e')
			ORDER BY CASE WHEN p.objsubid = 0 AND p.relkind IN ('r', 'p', 'f') THEN 0
				WHEN p.objsubid = 0 AND p.relkind IN ('v', 'm') THEN 1 ELSE 2 END, 1");
	}

	/**
	 * @param $start As for dropEffects()
	 * @param $options 'schema': the schema that is dropped, to list what is
	 *        outside it first; 'refused': SQL for a 'reason' why PostgreSQL
	 *        will not drop it; 'also' and 'alsoText': rows with the 'name's of
	 *        tables that lose the same thing (null: unknown); 'cascadeText', 'noneText'
	 */
	private static function printDrop($start, array $options = array()) {
		global $lang;

		if (!self::known()) return;

		// Part of something else, or of an extension: refused, with CASCADE too
		$found = self::select("SELECT (SELECT pg_catalog.pg_describe_object(d.refclassid, d.refobjid, d.refobjsubid)
				FROM pg_catalog.pg_depend d WHERE d.classid = s.classid AND d.objid = s.objid AND d.objsubid = s.objsubid
					AND d.deptype IN ('i', 'e', 'I', 'P', 'S') ORDER BY d.deptype LIMIT 1) AS part_of
			FROM ({$start}) s(classid, objid, objsubid)");
		$refused = isset($options['refused']) ? self::select($options['refused']) : array();
		$also = array_key_exists('also', $options) ? $options['also'] : array();
		$effects = $found ? self::dropEffects($start, $options['schema'] ?? null) : null;
		if (!$found || $refused === null || $also === null || $effects === null) {
			self::printUnknown();
			return;
		}
		$reason = $refused[0]['reason'] ?? null;
		if ($reason === null && $found[0]['part_of'] !== null) $reason = sprintf($lang['strdroppartof'], $found[0]['part_of']);
		if ($reason !== null) {
			echo "<p>", htmlspecialchars($reason), "</p>\n";
			return;
		}

		$always = $cascade = $outside = array();
		foreach ($effects as $row) {
			if ($row['cascade'] !== 't') $always[] = $row;
			elseif ($row['outside'] === 't') $outside[] = $row;
			else $cascade[] = $row;
		}
		self::printList($options['alsoText'] ?? '', array_column($also, 'name'));
		self::printObjects($lang['strdropalso'], $always);
		self::printObjects($options['cascadeText'] ?? $lang['strdropcascade'], $cascade);
		self::printObjects($lang['strdropoutside'], $outside);
		if (!$cascade && !$outside) echo "<p>", htmlspecialchars($options['noneText'] ?? $lang['strdropnocascade']), "</p>\n";
	}

	/** Better than nothing said, or "nothing depends on it", when a lookup failed */
	private static function printUnknown() {
		global $lang;
		echo "<p><strong>", htmlspecialchars($lang['strdropunknown']), "</strong></p>\n";
	}

	/** A list of dropEffects() rows, with totals when it is cut */
	private static function printObjects($title, array $rows) {
		global $lang;

		$lines = array();
		$tables = $views = $tuples = 0;
		foreach ($rows as $row) {
			$lines[] = $row['descr'] . self::rows($row['reltuples'], $lang['strrowsabout']);
			if ($row['kind'] === 'table') $tables++;
			elseif ($row['kind'] === 'view') $views++;
			$tuples += (float) $row['reltuples'];
		}
		$total = count($rows) > self::MAX_LINES
			? sprintf($lang['strdroptotal'], $tables, $views, count($rows) - $tables - $views) : '';
		// Tables nobody analyzed have no estimate: don't say 0
		if ($total !== '' && $tuples > 0) $total .= ' ' . sprintf($lang['strdroptotalrows'], number_format($tuples));
		self::printList($title, $lines, $total);
	}

	/**
	 * @param $title Plain text, like the lines
	 * @param $total Shown below a list that had to be cut
	 */
	private static function printList($title, array $lines, $total = '') {
		global $lang;

		if (!$lines) return;
		echo "<div class=\"ppa-effects\"><p>", htmlspecialchars($title), "</p>\n<ul>\n";
		foreach (array_slice($lines, 0, self::MAX_LINES) as $line)
			echo "<li>", htmlspecialchars($line), "</li>\n";
		if (count($lines) > self::MAX_LINES)
			echo "<li>", htmlspecialchars(sprintf($lang['strandmore'], count($lines) - self::MAX_LINES)), "</li>\n";
		echo "</ul>\n";
		if ($total !== '') echo "<p>", htmlspecialchars($total), "</p>\n";
		echo "</div>\n";
	}

	private static function rows($reltuples, $format) {
		return $reltuples === null ? '' : ' ' . sprintf($format, number_format((float) $reltuples));
	}

	private static function known() {
		global $data;
		return $data->major_version >= 9.3;
	}

	/** Rows by column name; null when the query fails (statement_timeout, say) */
	private static function select($sql) {
		global $data;

		// printUnknown() says so, without the SQL error
		$raise = $data->conn->raiseErrorFn;
		$data->conn->raiseErrorFn = false;
		$rs = $data->selectSet($sql);
		$data->conn->raiseErrorFn = $raise;
		if (!is_object($rs)) return null;
		$rows = array();
		while (is_object($rs) && !$rs->EOF) {
			$rows[] = $rs->fields;
			$rs->moveNext();
		}
		return $rows;
	}

	private static function literal($s) {
		global $data;
		$s = is_scalar($s) ? (string) $s : '';
		$data->clean($s);
		return "'{$s}'";
	}

	private static function schemaOid() {
		global $data;
		return "(SELECT oid FROM pg_catalog.pg_namespace WHERE nspname = " . self::literal($data->_schema) . ")";
	}
}
