<?php
/**
 * Indsigt: skrivebeskyttede databaseforespørgsler og læsning af plugin-filer.
 *
 * Intet her kan ændre data eller filer. Databaseforespørgsler skal være én
 * SELECT/SHOW/DESCRIBE/EXPLAIN-sætning, køres i en READ ONLY-transaktion, og
 * adgangskode-hashes, sessionsnøgler og hemmelige indstillinger skjules i svaret.
 * Plugin-filer kan kun læses inden for wp-content/plugins og mu-plugins, og
 * kendte hemmeligheder maskeres.
 */

defined( 'ABSPATH' ) || exit;

/* -------------------------------------------------------------------------
 * Databaseforespørgsler
 * ---------------------------------------------------------------------- */

/**
 * Fjerner strenge, citerede navne og kommentarer, så nøgleord kan tjekkes
 * uden at blive snydt af tekst inde i en streng.
 */
function keha_mcp_sql_strip( $sql ) {
	$sql = preg_replace( '~/\*.*?\*/~s', ' ', $sql );
	$sql = preg_replace( '~(--\s|#)[^\n]*~', ' ', $sql );
	$sql = preg_replace( "~'(?:[^'\\\\]|\\\\.|'')*'~s", "''", $sql );
	$sql = preg_replace( '~"(?:[^"\\\\]|\\\\.|"")*"~s', '""', $sql );
	$sql = preg_replace( '~`(?:[^`]|``)*`~s', '``', $sql );
	return $sql;
}

/**
 * Tjekker at forespørgslen kun læser. Returnerer [sql, type] eller WP_Error.
 */
function keha_mcp_sql_validate( $sql ) {
	global $wpdb;
	if ( ! is_string( $sql ) || '' === trim( $sql ) ) {
		return keha_mcp_error( 'sql_empty', 'Angiv en SQL-forespørgsel.' );
	}
	if ( strlen( $sql ) > 20000 ) {
		return keha_mcp_error( 'sql_long', 'Forespørgslen må højst være 20.000 tegn.' );
	}
	$sql = str_replace( '{prefix}', $wpdb->prefix, trim( $sql ) );
	$sql = rtrim( $sql, " \t\n\r;" );

	// Tom streng eller kommentarer i starten må ikke skjule det første nøgleord
	if ( preg_match( '~/\*|--\s|#~', substr( $sql, 0, 2 ) ) ) {
		return keha_mcp_error( 'sql_comment', 'Forespørgslen må ikke starte med en kommentar.' );
	}
	if ( false !== strpos( $sql, '/*!' ) ) {
		return keha_mcp_error( 'sql_comment', 'MySQL-specifikke kommentarer (/*! … */) er ikke tilladt.' );
	}

	$stripped = keha_mcp_sql_strip( $sql );
	if ( false !== strpos( $stripped, ';' ) ) {
		return keha_mcp_error( 'sql_multi', 'Kun én SQL-sætning ad gangen.' );
	}
	if ( ! preg_match( '~\A\s*\(?\s*(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN|WITH)\b~i', $stripped, $m ) ) {
		return keha_mcp_error( 'sql_readonly', 'Kun læsning er tilladt: SELECT, SHOW, DESCRIBE, EXPLAIN eller WITH … SELECT. Brug {prefix} for tabelpræfikset.' );
	}
	$forbidden = 'INSERT|UPDATE|DELETE|REPLACE|DROP|ALTER|CREATE|TRUNCATE|RENAME|GRANT|REVOKE|LOCK|UNLOCK|HANDLER|LOAD|CALL|DO|SET|INTO|OUTFILE|DUMPFILE|LOAD_FILE|SLEEP|BENCHMARK|GET_LOCK|RELEASE_LOCK|SHUTDOWN|KILL|FLUSH|RESET|PURGE|INSTALL|UNINSTALL|PREPARE|EXECUTE|DEALLOCATE';
	if ( preg_match( '~\b(' . $forbidden . ')\b~i', $stripped, $bad ) ) {
		return keha_mcp_error( 'sql_readonly', 'Forespørgslen indeholder "' . strtoupper( $bad[1] ) . '", som ikke er tilladt. Kun læsning er tilladt.' );
	}
	return array( $sql, strtoupper( $m[1] ) );
}

/** Skjuler adgangskode-hashes, sessionsnøgler og hemmelige indstillinger. */
function keha_mcp_sql_redact_row( array $row, &$count ) {
	$secret_name = '~(^user_pass$|^user_activation_key$|pass(word|wd)?$|secret|token|api_?key|private_?key|_salt$|^auth_key|^secure_auth|^logged_in_key|^nonce_key)~i';
	$secret_meta = '~(session_tokens|secret|token|password|api_?key|private_?key|application_passwords|_salt$)~i';
	foreach ( $row as $col => $val ) {
		if ( null === $val ) {
			continue;
		}
		if ( preg_match( $secret_name, (string) $col ) ) {
			$row[ $col ] = '[skjult]';
			$count++;
		}
	}
	// option_value/meta_value skjules, når navnet i samme række ligner en hemmelighed
	foreach ( array( 'option_name' => 'option_value', 'meta_key' => 'meta_value' ) as $key_col => $val_col ) {
		if ( isset( $row[ $key_col ], $row[ $val_col ] ) && preg_match( $secret_meta, (string) $row[ $key_col ] ) ) {
			$row[ $val_col ] = '[skjult]';
			$count++;
		}
	}
	return $row;
}

function keha_mcp_db_query( $input ) {
	global $wpdb;
	$in    = keha_mcp_input( $input );
	$check = keha_mcp_sql_validate( $in['sql'] ?? '' );
	if ( is_wp_error( $check ) ) {
		return $check;
	}
	list( $sql, $type ) = $check;
	$limit = max( 1, min( 1000, (int) ( $in['limit'] ?? 100 ) ) );

	// SELECT/WITH uden LIMIT får en grænse; ét ekstra række afslører, om der er flere
	$added_limit = false;
	if ( in_array( $type, array( 'SELECT', 'WITH' ), true ) && ! preg_match( '~\bLIMIT\s+\d+~i', keha_mcp_sql_strip( $sql ) ) ) {
		$sql        .= ' LIMIT ' . ( $limit + 1 );
		$added_limit = true;
	}

	$suppress = $wpdb->suppress_errors( true );
	// Databasen afviser selv skrivning i en READ ONLY-transaktion (InnoDB, MySQL 5.6+/MariaDB 10.0+)
	$readonly = false !== $wpdb->query( 'START TRANSACTION READ ONLY' );
	// Tidsgrænse på 10 sekunder (MySQL og MariaDB har hver sin indstilling)
	$wpdb->query( 'SET SESSION MAX_EXECUTION_TIME = 10000' );
	$wpdb->query( 'SET SESSION max_statement_time = 10' );
	$t0    = microtime( true );
	$rows  = $wpdb->get_results( $sql, ARRAY_A );
	$ms    = (int) round( ( microtime( true ) - $t0 ) * 1000 );
	$error = $wpdb->last_error;
	if ( $readonly ) {
		$wpdb->query( 'ROLLBACK' );
	}
	$wpdb->suppress_errors( $suppress );

	if ( '' !== (string) $error ) {
		return keha_mcp_error( 'sql_error', 'Databasen svarede: ' . $error );
	}
	$rows      = is_array( $rows ) ? $rows : array();
	$truncated = count( $rows ) > $limit;
	$rows      = array_slice( $rows, 0, $limit );
	$redacted  = 0;
	foreach ( $rows as $i => $row ) {
		$rows[ $i ] = keha_mcp_sql_redact_row( $row, $redacted );
	}
	return array(
		'table_prefix'   => $wpdb->prefix,
		'rows_returned'  => count( $rows ),
		'truncated'      => $truncated,
		'limit'          => $limit,
		'limit_added'    => $added_limit,
		'read_only_txn'  => $readonly,
		'redacted'       => $redacted,
		'duration_ms'    => $ms,
		'columns'        => $rows ? array_keys( $rows[0] ) : array(),
		'rows'           => $rows,
	);
}

/* -------------------------------------------------------------------------
 * Plugin-filer
 * ---------------------------------------------------------------------- */

function keha_mcp_plugin_roots() {
	$roots = array();
	foreach ( array( 'plugins' => WP_PLUGIN_DIR, 'mu-plugins' => defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : '' ) as $key => $dir ) {
		$real = $dir ? realpath( $dir ) : false;
		if ( $real && is_dir( $real ) ) {
			$roots[ $key ] = $real;
		}
	}
	return $roots;
}

function keha_mcp_plugin_readable_extensions() {
	return array( 'php', 'js', 'mjs', 'cjs', 'css', 'scss', 'json', 'txt', 'md', 'html', 'htm', 'xml', 'svg', 'yml', 'yaml', 'pot', 'po', 'sql', 'twig', 'mustache', 'tpl', 'ts', 'tsx', 'jsx', 'vue', 'log', 'neon', 'dist', 'lock', 'ini' );
}

/** Mapper, der aldrig gennemgås. */
function keha_mcp_plugin_skip_dir( $name ) {
	return '' === $name || '.' === $name[0] || in_array( $name, array( 'node_modules' ), true );
}

/**
 * Relativ sti → fuld sti inden for den valgte rod, uden links ud af roden.
 */
function keha_mcp_plugin_path( $root, $path ) {
	$path = ltrim( str_replace( '\\', '/', (string) $path ), '/' );
	if ( '' === $path || strlen( $path ) > 400 || preg_match( '~(^|/)\.\.?(/|$)|\x00~', $path ) ) {
		return keha_mcp_error( 'plugin_path', 'Angiv en relativ sti, fx linkedfetch/linkedfetch.php. ".." er ikke tilladt.' );
	}
	foreach ( explode( '/', $path ) as $part ) {
		if ( '' === $part || '.' === $part[0] ) {
			return keha_mcp_error( 'plugin_path', 'Skjulte filer og mapper kan ikke læses.' );
		}
	}
	$full = $root . '/' . $path;
	$real = realpath( $full );
	if ( ! $real || 0 !== strpos( $real, $root . DIRECTORY_SEPARATOR ) ) {
		return keha_mcp_error( 'plugin_not_found', 'Filen findes ikke i plugin-mappen: ' . $path, 404 );
	}
	if ( ! is_file( $real ) ) {
		return keha_mcp_error( 'plugin_not_file', 'Stien er en mappe. Brug list-plugin-files.', 400 );
	}
	return $real;
}

/** Maskerer kendte hemmeligheder i en tekst. Returnerer [tekst, antal]. */
function keha_mcp_mask_secrets( $text ) {
	$count    = 0;
	$patterns = array(
		// define( 'NOGET_KEY', 'værdi' ) og lignende konstanter
		"~(define\s*\(\s*['\"][A-Z0-9_]*(?:KEY|SECRET|PASSWORD|PASS|TOKEN|SALT)[A-Z0-9_]*['\"]\s*,\s*)(['\"])(?:(?!\\2).){6,}\\2~i" => '$1$2[skjult]$2',
		// Private nøgler i PEM-format
		'~-----BEGIN [A-Z ]*PRIVATE KEY-----.*?-----END [A-Z ]*PRIVATE KEY-----~s' => '-----BEGIN PRIVATE KEY----- [skjult] -----END PRIVATE KEY-----',
		// Kendte nøgleformater
		'~\b(sk-(?:ant-|proj-)?[A-Za-z0-9_-]{20,}|ghp_[A-Za-z0-9]{30,}|github_pat_[A-Za-z0-9_]{30,}|xox[abposr]-[A-Za-z0-9-]{10,}|AKIA[0-9A-Z]{16}|AIza[0-9A-Za-z_-]{35})\b~' => '[skjult]',
	);
	foreach ( $patterns as $re => $rep ) {
		$text = preg_replace( $re, $rep, $text, -1, $n );
		$count += (int) $n;
	}
	return array( $text, $count );
}

function keha_mcp_list_plugin_files( $input ) {
	$in    = keha_mcp_input( $input );
	$roots = keha_mcp_plugin_roots();
	$scope = $in['scope'] ?? 'plugins';
	if ( ! isset( $roots[ $scope ] ) ) {
		return keha_mcp_error( 'plugin_scope', 'Ukendt eller manglende mappe. Mulige: ' . implode( ', ', array_keys( $roots ) ) . '.' );
	}
	$root = $roots[ $scope ];
	$base = $root;
	$dir  = trim( str_replace( '\\', '/', (string) ( $in['directory'] ?? '' ) ), '/' );
	if ( '' !== $dir ) {
		if ( strlen( $dir ) > 400 || preg_match( '~(^|/)\.~', $dir ) ) {
			return keha_mcp_error( 'plugin_path', 'Angiv en relativ mappe, fx "linkedfetch". Skjulte mapper og ".." er ikke tilladt.' );
		}
		$real = realpath( $root . '/' . $dir );
		if ( ! $real || 0 !== strpos( $real, $root . DIRECTORY_SEPARATOR ) || ! is_dir( $real ) ) {
			return keha_mcp_error( 'plugin_not_found', 'Mappen findes ikke: ' . $dir, 404 );
		}
		$base = $real;
	}
	$pattern  = (string) ( $in['pattern'] ?? '' );
	$offset   = max( 0, (int) ( $in['offset'] ?? 0 ) );
	$readable = keha_mcp_plugin_readable_extensions();

	$all    = array();
	$capped = false;
	$it     = new RecursiveIteratorIterator(
		new RecursiveCallbackFilterIterator(
			new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ),
			function ( $f ) {
				return ! $f->isLink() && ! ( $f->isDir() && keha_mcp_plugin_skip_dir( $f->getFilename() ) ) && '.' !== $f->getFilename()[0];
			}
		)
	);
	$it->setMaxDepth( empty( $in['recursive'] ) && '' === $dir ? 1 : 12 );
	foreach ( $it as $f ) {
		if ( ! $f->isFile() ) {
			continue;
		}
		$rel = ltrim( str_replace( '\\', '/', substr( $f->getPathname(), strlen( $root ) ) ), '/' );
		if ( '' !== $pattern && ! fnmatch( $pattern, $rel ) && ! fnmatch( $pattern, $f->getFilename() ) ) {
			continue;
		}
		if ( count( $all ) >= 20000 ) {
			$capped = true;
			break;
		}
		$all[ $rel ] = array(
			'path'     => $rel,
			'size'     => $f->getSize(),
			'readable' => in_array( strtolower( $f->getExtension() ), $readable, true ),
		);
	}
	ksort( $all, SORT_STRING );
	$total = count( $all );
	$files = array_slice( array_values( $all ), $offset, 500 );
	$next  = $offset + count( $files );
	return array(
		'scope'       => $scope,
		'directory'   => $dir,
		'total'       => $total,
		'capped'      => $capped,
		'offset'      => $offset,
		'next_offset' => $next < $total ? $next : null,
		'files'       => $files,
		'hint'        => '' === $dir && empty( $in['recursive'] ) ? 'Viser kun øverste niveau og én mappe ned. Angiv directory (fx "linkedfetch") eller recursive=true for at se mere.' : null,
	);
}

function keha_mcp_read_plugin_file( $input ) {
	$in    = keha_mcp_input( $input );
	$roots = keha_mcp_plugin_roots();
	$scope = $in['scope'] ?? 'plugins';
	if ( ! isset( $roots[ $scope ] ) ) {
		return keha_mcp_error( 'plugin_scope', 'Ukendt eller manglende mappe. Mulige: ' . implode( ', ', array_keys( $roots ) ) . '.' );
	}
	$full = keha_mcp_plugin_path( $roots[ $scope ], $in['path'] ?? '' );
	if ( is_wp_error( $full ) ) {
		return $full;
	}
	$ext = strtolower( pathinfo( $full, PATHINFO_EXTENSION ) );
	if ( ! in_array( $ext, keha_mcp_plugin_readable_extensions(), true ) ) {
		return keha_mcp_error( 'plugin_type', 'Filtypen .' . $ext . ' kan ikke læses som tekst.' );
	}
	$size = filesize( $full );
	if ( false === $size || $size > 5 * 1024 * 1024 ) {
		return keha_mcp_error( 'plugin_size', 'Filen er større end 5 MiB.' );
	}
	$data = (string) file_get_contents( $full ); // phpcs:ignore
	if ( false !== strpos( substr( $data, 0, 8000 ), "\x00" ) ) {
		return keha_mcp_error( 'plugin_binary', 'Filen ser ud til at være binær.' );
	}
	$lines = preg_split( "/\r\n|\n|\r/", $data );
	$total = count( $lines );
	$start = max( 1, (int) ( $in['start_line'] ?? 1 ) );
	$end   = min( $total, (int) ( $in['end_line'] ?? $total ), $start + 1999 );
	$num   = ! isset( $in['line_numbers'] ) || $in['line_numbers'];
	$out   = array();
	$bytes = 0;
	for ( $i = $start; $i <= $end; $i++ ) {
		$line   = $lines[ $i - 1 ];
		$bytes += strlen( $line ) + 1;
		if ( $bytes > 200000 && $i > $start ) {
			$end = $i - 1;
			break;
		}
		$out[] = $num ? $i . "\t" . $line : $line;
	}
	list( $content, $masked ) = keha_mcp_mask_secrets( implode( "\n", $out ) );
	return array(
		'scope'       => $scope,
		'path'        => ltrim( str_replace( '\\', '/', (string) $in['path'] ), '/' ),
		'size'        => $size,
		'total_lines' => $total,
		'start_line'  => $start,
		'end_line'    => $end,
		'next_start'  => $end < $total ? $end + 1 : null,
		'masked'      => $masked,
		'content'     => $content,
	);
}

/* -------------------------------------------------------------------------
 * Registrering
 * ---------------------------------------------------------------------- */

function keha_mcp_register_inspect_abilities() {
	$admin = function () {
		return current_user_can( 'manage_options' ) && ( ! is_multisite() || is_super_admin() );
	};
	$scope = array( 'type' => 'string', 'enum' => array( 'plugins', 'mu-plugins' ), 'default' => 'plugins', 'description' => 'plugins = wp-content/plugins, mu-plugins = wp-content/mu-plugins.' );

	keha_mcp_register( 'keha/db-query', array(
		'label'               => 'Databaseforespørgsel (kun læsning)',
		'description'         => 'Kører én læsende SQL-sætning (SELECT, SHOW, DESCRIBE, EXPLAIN eller WITH … SELECT) mod WordPress-databasen. Skriv {prefix} for tabelpræfikset, fx "SELECT COUNT(*) FROM {prefix}posts". Uden LIMIT returneres højst limit rækker (standard 100, højst 1000), og truncated=true betyder, at der er flere. Skrivning er ikke mulig: sætningen tjekkes og køres i en READ ONLY-transaktion. Adgangskode-hashes, sessionsnøgler og hemmelige indstillinger vises som [skjult]. Brug SHOW TABLES for at se tabellerne.',
		'input_schema'        => array(
			'type'                 => 'object',
			'required'             => array( 'sql' ),
			'additionalProperties' => false,
			'properties'           => array(
				'sql'   => array( 'type' => 'string', 'description' => 'Én SQL-sætning, der kun læser. {prefix} erstattes med tabelpræfikset.' ),
				'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'default' => 100 ),
			),
		),
		'execute_callback'    => 'keha_mcp_db_query',
		'permission_callback' => $admin,
		'readonly'            => true,
		'idempotent'          => true,
	) );

	keha_mcp_register( 'keha/list-plugin-files', array(
		'label'               => 'List plugin-filer',
		'description'         => 'Lister filer i wp-content/plugins (eller mu-plugins) med størrelse, og om de kan læses som tekst. Uden directory vises de øverste to niveauer; angiv directory (fx "linkedfetch") eller recursive=true for at gå i dybden. pattern filtrerer, fx "*.php". Højst 500 pr. side (brug offset).',
		'input_schema'        => array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'scope'     => $scope,
				'directory' => array( 'type' => 'string', 'description' => 'Mappe relativt til plugin-mappen, fx "keha-mcp/includes".' ),
				'pattern'   => array( 'type' => 'string', 'description' => 'Filnavnsmønster, fx "*.php".' ),
				'recursive' => array( 'type' => 'boolean', 'default' => false ),
				'offset'    => array( 'type' => 'integer', 'minimum' => 0, 'default' => 0 ),
			),
		),
		'execute_callback'    => 'keha_mcp_list_plugin_files',
		'permission_callback' => $admin,
		'readonly'            => true,
		'idempotent'          => true,
	) );

	keha_mcp_register( 'keha/read-plugin-file', array(
		'label'               => 'Læs plugin-fil',
		'description'         => 'Læser en tekstfil i wp-content/plugins (eller mu-plugins) med linjenumre (linjenummer + tab + indhold). Store filer læses i bidder med start_line/end_line (højst 2000 linjer eller ca. 200 KB pr. kald; next_start viser, hvor næste bid begynder). Kendte hemmeligheder (nøgler, adgangskoder i define(), private nøgler) maskeres. Kun læsning.',
		'input_schema'        => array(
			'type'                 => 'object',
			'required'             => array( 'path' ),
			'additionalProperties' => false,
			'properties'           => array(
				'scope'        => $scope,
				'path'         => array( 'type' => 'string', 'description' => 'Relativ sti, fx "linkedfetch/linkedfetch.php".' ),
				'start_line'   => array( 'type' => 'integer', 'minimum' => 1 ),
				'end_line'     => array( 'type' => 'integer', 'minimum' => 1 ),
				'line_numbers' => array( 'type' => 'boolean', 'default' => true ),
			),
		),
		'execute_callback'    => 'keha_mcp_read_plugin_file',
		'permission_callback' => $admin,
		'readonly'            => true,
		'idempotent'          => true,
	) );
}
