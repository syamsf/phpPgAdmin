<?php

/**
 * Says where a foreign table's data comes from, from what
 * Postgres::getForeignTableSource() read in the local catalogs.
 */
class ForeignSource {

	/**
	 * Whether an option of this name holds something not to be shown
	 */
	static function isSecretOption(string $name): bool {
		$name = strtolower($name);
		// postgres_fdw's password_required is a yes/no setting
		if ($name === 'password_required') return false;
		return preg_match('/pass|secret|key|token/', $name) === 1;
	}

	/**
	 * The database and address of a server, as far as its options name them
	 */
	static function location(array $serverOptions): string {
		$db = (string) ($serverOptions['dbname'] ?? '');
		$address = (string) ($serverOptions['host'] ?? '');
		if ($address === '') $address = (string) ($serverOptions['hostaddr'] ?? '');
		if ($address !== '' && isset($serverOptions['port'])) $address .= ':' . $serverOptions['port'];

		if ($db !== '' && $address !== '') return "{$db} @ {$address}";
		return $db . $address;
	}

	/**
	 * schema.table on the remote side; postgres_fdw uses the local names
	 * for what the table's options leave out
	 */
	static function remoteName(array $source, string $schema, string $table): string {
		$options = $source['table_options'];
		return ($options['schema_name'] ?? $schema) . '.' . ($options['table_name'] ?? $table);
	}

	/**
	 * One line of plain text (not escaped) about a foreign table's source
	 * @param $source What getForeignTableSource() returned
	 * @param $schema The local schema
	 * @param $table The local table
	 */
	static function text(array $source, string $schema, string $table): string {
		if ($source['wrapper'] === 'postgres_fdw') {
			$location = self::location($source['server_options']);
			return $source['server'] . ($location !== '' ? " → {$location}" : '')
				. ', table ' . self::remoteName($source, $schema, $table);
		}

		// Another wrapper: its options mean nothing to us, so list them
		$text = "{$source['server']} ({$source['wrapper']})";
		foreach ($source['table_options'] as $name => $value) {
			$text .= ", {$name}=" . (self::isSecretOption($name) ? '***' : $value);
		}
		return $text;
	}
}
