<?php

/**
 * Overrides default ADODB error handler to provide nicer error handling.
 *
 * $Id: errorhandler.inc.php,v 1.20 2005/11/13 08:39:49 chriskl Exp $
 */

if (! defined('ADODB_ERROR_HANDLER'))
	define('ADODB_ERROR_HANDLER','Error_Handler');

/**
 * Default Error Handler. This will be called with the following params
 *
 * @param $dbms		the RDBMS you are connecting to
 * @param $fn		the name of the calling function (in uppercase)
 * @param $errno		the native error number from the database
 * @param $errmsg	the native error msg from the database
 * @param $p1		$fn specific parameter - see below
 * @param $P2		$fn specific parameter - see below
 */
/**
 * The server's message for a failed connection, without PHP's prefix,
 * or '' when there is none.
 */
function loginErrorDetail($errmsg) {
	$last = error_get_last();
	$text = '';
	if ($last && preg_match('/pg_p?connect\(\)/', $last['message'])) {
		$text = $last['message'];
	} elseif (is_string($errmsg) && $errmsg !== 'Database connection failed') {
		$text = $errmsg;
	}
	// PHP's message may come HTML-escaped (html_errors); it is printed escaped.
	$text = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
	$text = preg_replace('/^.*?Unable to connect to PostgreSQL server:\s*/s', '', $text);
	$text = preg_replace('/^pg_p?connect\(\):\s*/', '', $text);
	return trim($text);
}

/**
 * The $lang key of the plain-language reason for a failed login, picked
 * from the server's message, or '' when it doesn't match a case we know.
 */
function loginErrorReasonKey($detail) {
	global $lang;
	$cases = array(
		// PgBouncer, before it looks at the login (see Misc::startupOptions).
		'/unsupported startup parameter/i' => 'strloginpgbouncer',
		'/password authentication failed|authentication failed for user|no password supplied|password is required/i' => 'strloginbadpassword',
		'/no pg_hba\.conf entry|pg_hba\.conf rejects/i' => 'strloginhba',
		'/permission denied for database/i' => 'strloginnoconnect',
		'/role "[^"]*" does not exist/i' => 'strloginnorole',
		'/database "[^"]*" does not exist/i' => 'strloginnodb',
		'/could not translate host name|Name or service not known|nodename nor servname/i' => 'strloginnohost',
		'/Connection refused|timeout expired|timed out|No route to host|Network is unreachable|could not connect to server/i' => 'strloginunreachable',
		'/SSL|certificate/i' => 'strloginssl',
		'/too many (clients|connections)|remaining connection slots/i' => 'strlogintoomany',
		'/not permitted to log in/i' => 'strloginnologin',
	);
	foreach ($cases as $re => $key) {
		if (preg_match($re, $detail) && isset($lang[$key])) return $key;
	}
	return '';
}

/**
 * A plain-language reason for a failed login, or '' (see loginErrorReasonKey).
 */
function loginErrorReason($detail) {
	global $lang;
	$key = loginErrorReasonKey($detail);
	return $key === '' ? '' : $lang[$key];
}

/**
 * Whether a failed connection says only that this one database turned the
 * login away (pg_hba.conf, no CONNECT privilege, no such database), so the
 * login itself still holds: true only for a database other than the one
 * the login is for (its own database, or the server's default database).
 * A wrong password or an unreachable server is never just the database.
 * @param $detail string the server's message (loginErrorDetail)
 * @param $database string the database that was being opened
 * @param $loginDatabase string the database the login is for
 */
function loginFailureIsDatabaseOnly($detail, $database, $loginDatabase) {
	$database = (string) $database;
	if ($detail === '' || $database === '' || $database === (string) $loginDatabase) return false;
	// libpq can try twice (SSL, then without) and report both: any word of
	// the password being refused decides.
	if (loginErrorReasonKey($detail) === 'strloginbadpassword') return false;
	return (bool) preg_match('/no pg_hba\.conf entry|pg_hba\.conf rejects|permission denied for database'
		. '|database "[^"]*" does not exist/i', $detail);
}

/**
 * The answer when a database turned a working login away (see
 * loginFailureIsDatabaseOnly): a message in the tree for a tree branch,
 * otherwise a page that says so. The login stays.
 */
function ppa_database_refused($database, $reason) {
	global $lang, $misc, $plugin_manager;

	$text = sprintf($lang['strdbrefused'], $database);
	$action = isset($_REQUEST['action']) && is_scalar($_REQUEST['action']) ? (string) $_REQUEST['action'] : '';
	if ($action === 'tree' || $action === 'subtree') {
		header('Content-Type: text/xml; charset=UTF-8');
		header('Cache-Control: no-cache');
		$attr = function ($v) { return htmlspecialchars($v, ENT_QUOTES | ENT_XML1, 'UTF-8'); };
		echo "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<tree>\n";
		echo '<tree text="', $attr($text), '" tooltip="', $attr($reason), '" icon="',
			$attr($misc->icon('ObjectNotFound')), "\" />\n</tree>\n";
		return;
	}
	// The connection comes before lib.inc.php makes the plugin manager.
	if (!isset($plugin_manager))
		$plugin_manager = new PluginManager($_SESSION['webdbLanguage'] ?? 'english');
	$misc->printHeader($lang['strdatabase']);
	$misc->printBody();
	$misc->printTrail('server');
	echo "<div class=\"message error\" role=\"alert\"><p><strong>", htmlspecialchars($text), "</strong>";
	if ($reason !== '') echo " ", htmlspecialchars($reason);
	echo "</p>\n</div>\n";
	$misc->printFooter();
}

function Error_Handler($dbms, $fn, $errno, $errmsg, $p1=false, $p2=false)
{
	global $lang, $conf;
	global $misc, $appName, $appVersion, $appLangFiles;

	switch($fn) {
	case 'EXECUTE':
		$sql = $p1;
		$inputparams = $p2;
		
		$s = "<p><b>{$lang['strsqlerror']}</b><br />" . $misc->printVal($errmsg,'errormsg') . "</p>
		      <p><b>{$lang['strinstatement']}</b><br />" . $misc->printVal($sql) . "</p>
		";
		$box = "<table class=\"error\" role=\"alert\" cellpadding=\"5\"><tr><td>{$s}</td></tr></table>\n";
		if (isset($misc) && method_exists($misc, 'showError')) $misc->showError($box);
		else echo $box;

		break;

	case 'PCONNECT':
	case 'CONNECT':
		$_failed = true;
		global $_reload_browser;
		$_reload_browser = true;
		unset($_SESSION['sharedUsername']);
		unset($_SESSION['sharedPassword']);
		$_failed_login = $_SESSION['webdbLogin'][$_REQUEST['server'] ?? ''] ?? array();
		if (!is_array($_failed_login)) $_failed_login = array();
		// Keep the name that was tried for the form (login.php): the login
		// was posted, then redirected, so it isn't in $_POST any more. Not
		// for a saved login: its username isn't something the user typed.
		$loginUsername = isset($_failed_login['vault_credential']) ? '' : ($_failed_login['username'] ?? '');
		$msg = $lang['strloginfailed'];
		// ADOdb only keeps "Database connection failed"; the server's own
		// reason is in the warning pg_connect() raised just before.
		$loginErrorDetail = loginErrorDetail($errmsg);
		$loginErrorReason = loginErrorReason($loginErrorDetail);
		// One database refusing a login that works (the tree reopening
		// Cloud SQL's cloudsqladmin, say) doesn't end the login: only that
		// database can't be opened. Not a failed login for the vault either.
		$_failed_db = is_string($p2) ? $p2 : '';
		$_login_info = isset($misc) ? $misc->getServerInfo() : null;
		$_login_db = $_login_info['database'] ?? $_login_info['defaultdb'] ?? 'postgres';
		if (!empty($_failed_login) && loginFailureIsDatabaseOnly($loginErrorDetail, $_failed_db, $_login_db)) {
			error_log('phpPgAdmin could not open database ' . $_failed_db . ': '
				. preg_replace('/\s+/', ' ', $loginErrorDetail));
			ppa_database_refused($_failed_db, $loginErrorReason);
			exit;
		}
		// The vault's audit row, rate limit and "password needs updating".
		if (function_exists('ppa_vault_login_failed'))
			ppa_vault_login_failed($_failed_login, $loginErrorDetail);
		unset($_SESSION['webdbLogin'][$_REQUEST['server'] ?? '']);
		if ($loginErrorDetail !== '')
			error_log('phpPgAdmin login failed: ' . preg_replace('/\s+/', ' ', $loginErrorDetail));
		include('./login.php');
		exit;
		break;
	default:
		$s = htmlspecialchars("$dbms error: [$errno: $errmsg] in $fn(" . (is_scalar($p1) ? $p1 : '') . ", " . (is_scalar($p2) ? $p2 : '') . ")") . "\n";
		$box = "<table class=\"error\" role=\"alert\" cellpadding=\"5\"><tr><td>{$s}</td></tr></table>\n";
		if (isset($misc) && method_exists($misc, 'showError')) $misc->showError($box);
		else echo $box;
		break;
	}
	/*
	* Log connection error somewhere
	*	0 message is sent to PHP's system logger, using the Operating System's system
	*		logging mechanism or a file, depending on what the error_log configuration
	*		directive is set to.
	*	1 message is sent by email to the address in the destination parameter.
	*		This is the only message type where the fourth parameter, extra_headers is used.
	*		This message type uses the same internal function as mail() does.
	*	2 message is sent through the PHP debugging connection.
	*		This option is only available if remote debugging has been enabled.
	*		In this case, the destination parameter specifies the host name or IP address
	*		and optionally, port number, of the socket receiving the debug information.
	*	3 message is appended to the file destination
	*/
	if (defined('ADODB_ERROR_LOG_TYPE')) {
		$t = date('Y-m-d H:i:s');
		if (defined('ADODB_ERROR_LOG_DEST'))
			error_log("($t) $s", ADODB_ERROR_LOG_TYPE, ADODB_ERROR_LOG_DEST);
		else
			error_log("($t) $s", ADODB_ERROR_LOG_TYPE);
	}
}
?>
