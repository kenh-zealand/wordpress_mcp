<?php
/**
 * Test af indsigtsværktøjerne (db-query, list-plugin-files, read-plugin-file).
 *
 * Databasedelen kører mod en rigtig MySQL/MariaDB, så det kontrolleres, at
 * READ ONLY-transaktionen faktisk afviser skrivning:
 *   KEHA_TEST_DB="host;user;pass;database" php tests/inspect.php
 * Uden KEHA_TEST_DB testes kun tjek af SQL og filværktøjerne.
 */
error_reporting( E_ALL );
set_error_handler( function ( $s, $m, $f, $l ) { throw new ErrorException( $m, 0, $s, $f, $l ); } );
$tmp = __DIR__ . '/.tmp/' . bin2hex( random_bytes( 6 ) );
mkdir( $tmp . '/wp-content/plugins/demo/inc', 0777, true );
mkdir( $tmp . '/wp-content/plugins/demo/.git', 0777, true );
mkdir( $tmp . '/wp-content/plugins/demo/node_modules/x', 0777, true );
mkdir( $tmp . '/outside', 0777, true );
define( 'ABSPATH', $tmp . '/' );
define( 'WP_PLUGIN_DIR', $tmp . '/wp-content/plugins' );
define( 'ARRAY_A', 'ARRAY_A' );
class WP_Error { public $code, $message; function __construct( $c, $m, $d = null ) { $this->code = $c; $this->message = $m; } function get_error_code() { return $this->code; } }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function current_user_can( $c ) { return $GLOBALS['admin']; }
function is_multisite() { return false; }
function is_super_admin() { return false; }
function wp_register_ability( $n, $a ) { $GLOBALS['abilities'][ $n ] = $a; }
function apply_filters( $h, $v ) { return $v; }
$admin = true; $abilities = array(); $checks = 0;

class TestWpdb {
	public $prefix = 'wp_'; public $last_error = ''; public $queries = array(); private $db; private $suppress = false;
	function __construct( $db ) { $this->db = $db; }
	function suppress_errors( $s = true ) { $old = $this->suppress; $this->suppress = $s; return $old; }
	function query( $sql ) { $this->queries[] = $sql; $this->last_error = ''; if ( ! $this->db ) { return 0; }
		try { $r = $this->db->query( $sql ); } catch ( mysqli_sql_exception $e ) { $this->last_error = $e->getMessage(); return false; }
		return $r === false ? false : ( $r === true ? $this->db->affected_rows : $r->num_rows ); }
	function get_results( $sql, $o = null ) { $this->queries[] = $sql; $this->last_error = ''; if ( ! $this->db ) { return array(); }
		try { $r = $this->db->query( $sql ); } catch ( mysqli_sql_exception $e ) { $this->last_error = $e->getMessage(); return null; }
		return $r === true ? array() : $r->fetch_all( MYSQLI_ASSOC ); }
}
$db = null;
if ( getenv( 'KEHA_TEST_DB' ) ) {
	list( $h, $u, $p, $n ) = explode( ';', getenv( 'KEHA_TEST_DB' ) );
	mysqli_report( MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT );
	$db = new mysqli( $h, $u, $p, $n );
	$db->query( 'DROP TABLE IF EXISTS wp_users, wp_options, wp_demo' );
	$db->query( 'CREATE TABLE wp_users (ID INT PRIMARY KEY, user_login VARCHAR(50), user_pass VARCHAR(100)) ENGINE=InnoDB' );
	$db->query( "INSERT INTO wp_users VALUES (1,'kenneth','\$P\$hemmelighash')" );
	$db->query( 'CREATE TABLE wp_options (option_name VARCHAR(100), option_value TEXT) ENGINE=InnoDB' );
	$db->query( "INSERT INTO wp_options VALUES ('blogname','keha.dk'),('mailer_api_key','abc123'),('keha_mcp_oauth_secret','s3cret')" );
	$db->query( 'CREATE TABLE wp_demo (id INT PRIMARY KEY) ENGINE=InnoDB' );
	for ( $i = 1; $i <= 150; $i++ ) { $db->query( "INSERT INTO wp_demo VALUES ($i)" ); }
	$db->query( 'CREATE TABLE IF NOT EXISTS wp_myisam (id INT) ENGINE=MyISAM' );
}
$wpdb = new TestWpdb( $db );

require __DIR__ . '/../keha-mcp/includes/helpers.php';
require __DIR__ . '/../keha-mcp/includes/abilities-inspect.php';
keha_mcp_register_inspect_abilities();
function check( $c, $m ) { $GLOBALS['checks']++; if ( ! $c ) { throw new RuntimeException( 'FEJL: ' . $m ); } }
function call_tool( $name, $in = array() ) { $a = $GLOBALS['abilities'][ 'keha/' . $name ]; if ( ! ( $a['permission_callback'] )() ) { return new WP_Error( 'forbidden', '' ); } return ( $a['execute_callback'] )( $in ); }
function err( $r, $code ) { check( is_wp_error( $r ) && $r->code === 'keha_' . $code, 'Forventede ' . $code . ', fik ' . ( is_wp_error( $r ) ? $r->code . ' ' . $r->message : json_encode( $r ) ) ); }

check( count( $abilities ) === 3, 'tre værktøjer registreret' );
foreach ( $abilities as $a ) { check( $a['meta']['annotations']['readonly'] === true && $a['meta']['annotations']['destructive'] === false, 'skrivebeskyttet' ); }
check( in_array( 'keha/db-query', keha_mcp_ability_names(), true ) && in_array( 'keha/read-plugin-file', keha_mcp_ability_names(), true ), 'med på serveren' );

/* ---- SQL-tjek ---- */
foreach ( array(
	'SELECT * FROM {prefix}posts',
	'select id from wp_demo where note = \'; drop table x\'',
	'SHOW TABLES',
	'SHOW COLUMNS FROM {prefix}users',
	'DESCRIBE wp_users',
	'EXPLAIN SELECT 1',
	'WITH t AS (SELECT 1 AS a) SELECT a FROM t',
	'SELECT `update`, "delete" FROM wp_demo',
	'SELECT 1;',
	'(SELECT 1) UNION (SELECT 2)',
	"SELECT * FROM wp_options WHERE option_name LIKE '%update%' -- kommentar med DROP",
) as $ok ) {
	check( ! is_wp_error( keha_mcp_sql_validate( $ok ) ), 'tilladt: ' . $ok );
}
foreach ( array(
	'' => 'sql_empty',
	'UPDATE wp_users SET user_pass = 1' => 'sql_readonly',
	'DELETE FROM wp_users' => 'sql_readonly',
	'SELECT 1; DROP TABLE wp_users' => 'sql_multi',
	'SELECT * FROM wp_users INTO OUTFILE \'/tmp/x\'' => 'sql_readonly',
	'SELECT SLEEP(20)' => 'sql_readonly',
	'SELECT BENCHMARK(1000000, MD5(1))' => 'sql_readonly',
	'WITH t AS (SELECT 1) DELETE FROM wp_demo' => 'sql_readonly',
	'/* x */ DROP TABLE wp_users' => 'sql_comment',
	'SELECT /*!50000 1; DROP TABLE wp_users */' => 'sql_comment',
	'SELECT * FROM wp_users FOR UPDATE' => 'sql_readonly',
	'SELECT * FROM wp_users LOCK IN SHARE MODE' => 'sql_readonly',
	'SET @a = 1' => 'sql_readonly',
	'CALL proc()' => 'sql_readonly',
	'SELECT LOAD_FILE(\'/etc/passwd\')' => 'sql_readonly',
	'SELECT 1 INTO @x' => 'sql_readonly',
	str_repeat( 'x', 20001 ) => 'sql_long',
) as $bad => $code ) {
	err( keha_mcp_sql_validate( $bad ), $code );
}
check( keha_mcp_sql_validate( 'SELECT * FROM {prefix}posts' )[0] === 'SELECT * FROM wp_posts', '{prefix} erstattes' );

/* ---- Rigtig database ---- */
if ( $db ) {
	$r = call_tool( 'db-query', array( 'sql' => 'SELECT id FROM {prefix}demo ORDER BY id' ) );
	check( ! is_wp_error( $r ) && $r['rows_returned'] === 100 && $r['truncated'] && $r['limit_added'] && $r['read_only_txn'], 'standardgrænse 100 + truncated + read only' );
	$q = $wpdb->queries; $u = array_search( 'SELECT id FROM wp_demo ORDER BY id LIMIT 101', $q, true );
	check( false !== $u && $q[ $u - 3 ] === 'START TRANSACTION READ ONLY' && $q[ $u + 1 ] === 'ROLLBACK', 'forespørgslen køres inde i READ ONLY-transaktionen' );
	$r = call_tool( 'db-query', array( 'sql' => 'SELECT id FROM wp_demo ORDER BY id', 'limit' => 1000 ) );
	check( $r['rows_returned'] === 150 && ! $r['truncated'], 'alle 150 med højere grænse' );
	$r = call_tool( 'db-query', array( 'sql' => 'SELECT id FROM wp_demo ORDER BY id LIMIT 5', 'limit' => 3 ) );
	check( $r['rows_returned'] === 3 && $r['truncated'] && ! $r['limit_added'], 'egen LIMIT respekteres men skæres til limit' );
	$r = call_tool( 'db-query', array( 'sql' => 'SELECT * FROM wp_users' ) );
	check( $r['rows'][0]['user_pass'] === '[skjult]' && $r['rows'][0]['user_login'] === 'kenneth' && $r['redacted'] === 1, 'adgangskode-hash skjult' );
	$r = call_tool( 'db-query', array( 'sql' => 'SELECT option_name, option_value FROM wp_options ORDER BY option_name' ) );
	$vals = array_column( $r['rows'], 'option_value', 'option_name' );
	check( $vals['blogname'] === 'keha.dk' && $vals['mailer_api_key'] === '[skjult]' && $vals['keha_mcp_oauth_secret'] === '[skjult]', 'hemmelige indstillinger skjult' );
	$r = call_tool( 'db-query', array( 'sql' => 'SHOW TABLES' ) );
	check( ! is_wp_error( $r ) && $r['rows_returned'] >= 3, 'SHOW TABLES' );
	err( call_tool( 'db-query', array( 'sql' => 'SELECT * FROM findes_ikke' ) ), 'sql_error' );
	// Databasen selv afviser skrivning i READ ONLY-transaktionen
	$wpdb->query( 'START TRANSACTION READ ONLY' );
	$w = $wpdb->query( 'INSERT INTO wp_demo VALUES (999)' );
	$werr = $wpdb->last_error;
	$wpdb->query( 'ROLLBACK' );
	check( $w === false && false !== stripos( $werr, 'READ ONLY' ), 'READ ONLY-transaktion afviser INSERT: ' . $werr );
	check( (int) $db->query( 'SELECT COUNT(*) c FROM wp_demo' )->fetch_assoc()['c'] === 150, 'ingen rækker ændret' );
	// Efter et kald er transaktionen lukket, så almindelig skrivning virker igen
	$db->query( 'INSERT INTO wp_demo VALUES (151)' );
	check( (int) $db->query( 'SELECT COUNT(*) c FROM wp_demo' )->fetch_assoc()['c'] === 151, 'forbindelsen er normal bagefter' );
	$db->query( 'DROP TABLE IF EXISTS wp_users, wp_options, wp_demo, wp_myisam' );
	echo "Database: MariaDB/MySQL-test kørt\n";
} else {
	echo "Database: sprunget over (sæt KEHA_TEST_DB)\n";
}

/* ---- Plugin-filer ---- */
$P = WP_PLUGIN_DIR;
file_put_contents( "$P/demo/demo.php", "<?php\n// Demo\ndefine( 'DEMO_API_KEY', 'supersecretvalue123' );\n\$x = 'sk-ant-abcdefghijklmnopqrstuvwxyz012345';\necho 'hej';\n" );
file_put_contents( "$P/demo/inc/a.js", implode( "\n", array_map( function ( $i ) { return "line $i"; }, range( 1, 2500 ) ) ) );
file_put_contents( "$P/demo/logo.png", "\x89PNG\x00\x00" );
file_put_contents( "$P/demo/.git/config", 'x' );
file_put_contents( "$P/demo/node_modules/x/i.js", 'x' );
file_put_contents( "$P/hello.php", "<?php echo 1;" );
file_put_contents( "$tmp/outside/secret.php", 'TOP SECRET' );
symlink( "$tmp/outside", "$P/demo/link" );

$r = call_tool( 'list-plugin-files' );
$paths = array_column( $r['files'], 'path' );
check( in_array( 'hello.php', $paths, true ) && in_array( 'demo/demo.php', $paths, true ) && ! in_array( 'demo/inc/a.js', $paths, true ), 'øverste to niveauer' );
$r = call_tool( 'list-plugin-files', array( 'directory' => 'demo' ) );
$paths = array_column( $r['files'], 'path' );
check( in_array( 'demo/inc/a.js', $paths, true ) && ! preg_grep( '~\.git|node_modules|link/~', $paths ), 'rekursiv uden .git, node_modules og links' );
check( $r['files'][array_search( 'demo/logo.png', $paths, true )]['readable'] === false, 'png ikke læsbar' );
$r = call_tool( 'list-plugin-files', array( 'directory' => 'demo', 'pattern' => '*.php' ) );
check( array_column( $r['files'], 'path' ) === array( 'demo/demo.php' ), 'mønster' );
err( call_tool( 'list-plugin-files', array( 'directory' => '../outside' ) ), 'plugin_path' );
err( call_tool( 'list-plugin-files', array( 'directory' => 'demo/link' ) ), 'plugin_not_found' );

$r = call_tool( 'read-plugin-file', array( 'path' => 'demo/demo.php' ) );
check( strpos( $r['content'], "3\tdefine( 'DEMO_API_KEY', '[skjult]' );" ) !== false && strpos( $r['content'], 'sk-ant-' ) === false && $r['masked'] === 2, 'hemmeligheder maskeret' );
check( strpos( $r['content'], "5\techo 'hej';" ) !== false, 'almindelig kode vises' );
$r = call_tool( 'read-plugin-file', array( 'path' => 'demo/inc/a.js' ) );
check( $r['end_line'] === 2000 && $r['next_start'] === 2001 && $r['total_lines'] === 2500, 'bidder på 2000 linjer' );
$r = call_tool( 'read-plugin-file', array( 'path' => 'demo/inc/a.js', 'start_line' => 2400, 'line_numbers' => false ) );
check( strpos( $r['content'], "line 2400\nline 2401" ) === 0 && $r['next_start'] === null, 'start_line uden linjenumre' );
err( call_tool( 'read-plugin-file', array( 'path' => '../../outside/secret.php' ) ), 'plugin_path' );
err( call_tool( 'read-plugin-file', array( 'path' => 'demo/link/secret.php' ) ), 'plugin_not_found' );
err( call_tool( 'read-plugin-file', array( 'path' => 'demo/.git/config' ) ), 'plugin_path' );
err( call_tool( 'read-plugin-file', array( 'path' => 'demo/logo.png' ) ), 'plugin_type' );
err( call_tool( 'read-plugin-file', array( 'path' => 'demo' ) ), 'plugin_not_file' );
err( call_tool( 'read-plugin-file', array( 'path' => 'demo/findes-ikke.php' ) ), 'plugin_not_found' );
err( call_tool( 'read-plugin-file', array( 'path' => 'demo/demo.php', 'scope' => 'mu-plugins' ) ), 'plugin_scope' );

$admin = false;
check( is_wp_error( call_tool( 'db-query', array( 'sql' => 'SELECT 1' ) ) ) && is_wp_error( call_tool( 'read-plugin-file', array( 'path' => 'hello.php' ) ) ), 'kræver administrator' );

// Ryd op
$rm = function ( $p ) use ( &$rm ) { if ( is_link( $p ) || is_file( $p ) ) { unlink( $p ); return; } foreach ( scandir( $p ) as $f ) { if ( $f !== '.' && $f !== '..' ) { $rm( "$p/$f" ); } } rmdir( $p ); };
$rm( $tmp );
echo "PASS: $checks kontroller\n";
