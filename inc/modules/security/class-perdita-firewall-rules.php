<?php
/**
 * Perdita Firewall: the rules.
 *
 * Matches one request against the built-in rules and returns a verdict. No
 * side effects: this class reads no superglobal, option, or file apart from
 * the first 2 KB of an upload's temp file, and it writes nothing.
 * Perdita_Core_Firewall reads the request, sanitizes it, calls run(), and
 * acts on the verdict.
 *
 * Built-in exclusions (always on, see builtin_exclusions()): the search
 * parameter s, and the comment field on wp-comments-post.php, skip the
 * traversal and rfi categories and the sqli-005 tautology rule. Every other
 * SQL rule (UNION, stacked queries, time delays) still applies to them.
 *
 * Verdict: array(
 *   'action'   => 'allow' | 'block' | 'monitor',
 *   'reason'   => why the request was allowed without inspection, or '',
 *   'rule'     => rule id such as 'sqli-001', or '',
 *   'category' => sqli | xss | traversal | rfi | php_upload | anomaly | bad_bots
 *                 | probes | xmlrpc, or '',
 *   'field'    => where it matched: 'uri', 'ua', 'query:<name>', 'post:<name>',
 *                 'cookie:<name>', 'json:<name>', 'file:<name>', or '',
 *   'match'    => up to 120 bytes around the match,
 *   'ip'       => the visitor address,
 *   'notes'    => list of strings, such as 'inspection_truncated',
 *                 'inspection_budget_reached', or 'deferred',
 * )
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

class Perdita_Firewall_Rules {

	/**
	 * Bytes inspected per request. Inside it every value is inspected in
	 * full. Past it, a value gets LEAN_CAP bytes from each end, the verdict
	 * notes inspection_budget_reached, and a value with bytes left between
	 * the two is an anomaly (anomaly-003), so nothing hides in a part the
	 * engine never read.
	 */
	const INSPECT_BUDGET = 1048576;

	/**
	 * Head and tail size per value once INSPECT_BUDGET is spent.
	 */
	const LEAN_CAP = 4096;

	/**
	 * JSON nesting depth, the same as WordPress's REST server.
	 */
	const JSON_DEPTH = 512;

	/**
	 * Cap on the values walked in one request. Past it, the request is an
	 * anomaly (anomaly-001) instead of a silent pass.
	 */
	const LEAF_CAP = 20000;

	/**
	 * What stands in for a null byte once Perdita_Core_Firewall::clean_text()
	 * sanitized the request: the Unicode picture of one. trav-003 and
	 * upload-001 look for it.
	 */
	const NULL_MARK = "\u{2400}";

	/**
	 * Characters that can't start an attack on their own. A value made only of
	 * these skips the content regex unless it names a SQL keyword.
	 */
	const SAFE_CHARS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789 _.,-@';

	/**
	 * Compiled regex cache, keyed by the rule set it covers.
	 *
	 * @var array
	 */
	private static $regex = array();

	/**
	 * Whether the current run() hit the inspection cap.
	 *
	 * @var bool
	 */
	private static $truncated = false;

	/**
	 * Bytes inspected in the current run(), against INSPECT_BUDGET.
	 *
	 * @var int
	 */
	private static $inspected = 0;

	/**
	 * Whether the current run() spent INSPECT_BUDGET.
	 *
	 * @var bool
	 */
	private static $budget_reached = false;

	/**
	 * Values walked in the current run().
	 *
	 * @var int
	 */
	private static $leaves = 0;

	/* ---------- rules ---------- */

	/**
	 * Every built-in content rule, by category and stable id. Each pattern runs
	 * on a normalized value: URL and HTML entity decoded, SQL comments taken
	 * out, and lower case. Patterns look for structure (a quote, then a
	 * tautology, a column list after UNION SELECT, a function call with a
	 * number) and never for a bare keyword, so "1 Union Select Rd" and a
	 * product named "Drop Table" pass.
	 *
	 * @return array category => array( id => pattern without delimiters ).
	 */
	public static function rules() {
		$q = '[\'"`]';
		return array(
			'sqli'      => array(
				// UNION SELECT followed by a column list an attacker would use.
				'sqli-001' => '\bunion(?:[\s(]+(?:all|distinct))?(?:[\s(]|#[^\n]*\n)+select[\s(]+(?:null|\d+\s*(?:,|--|#|$|\)|from\b)|@@\w+|0x[0-9a-f]+|char\s*\(|concat(?:_ws)?\s*\(|group_concat\s*\(|(?:version|user|database|schema)\s*\(\s*\))',
				// UNION SELECT ... FROM anything within 300 characters.
				'sqli-002' => '\bunion(?:[\s(]+(?:all|distinct))?(?:[\s(]|#[^\n]*\n)+select[\s(].{0,300}?\bfrom\b\s*[\w`"(]',
				// Time-based blind injection: a delay with a number, a nested
				// paren, a variable, or a function call as its argument.
				'sqli-003' => '\b(?:sleep|pg_sleep|benchmark)\s*\(\s*(?:[\d(@]|[a-z_]\w*\s*\()|\bwaitfor\s+delay\s*(?:[\'"(@]|[a-z_]\w*\s*\()|\bdbms_pipe\.receive_message\s*\(',
				// Schema and file access.
				'sqli-004' => '\binformation_schema\b|\bmysql\.(?:user|db)\b|\bload_file\s*\(|\binto\s+(?:out|dump)file\b|\bsys\.(?:objects|tables|columns|user_summary)\b|\bpg_(?:catalog|shadow)\b|\bsqlite_master\b',
				// A quote or a number, then a tautology such as or 1=1 or 'x'='x'.
				'sqli-005' => $q . '\s*(?:or|and|xor|\|\||&&)\s*' . $q . '?(\w+)' . $q . '?\s*(?:=|<=>|\blike\b)\s*' . $q . '?\g{-1}\b|(?:^\s*-?\d+|[\'"`)])\s*(?:or|and|xor)\s+(\d+)\s*(?:=|<=>)\s*\g{-1}\b|' . $q . '\s*(?:or|\|\|)\s+(?:true|1)\s*(?:--|#|$)',
				// A quote that closes the string, then a comment that drops the rest.
				'sqli-006' => $q . '\s*\)*\s*(?:--[\s-]?[\w-]{0,3}|#|/\*)\s*$',
				// Stacked query after a closing quote, paren, or number.
				'sqli-007' => '[\'"`)\d]\s*;\s*(?:drop\s+(?:table|database)|delete\s+from|insert\s+into|update\s+[\w`]+\s+set|truncate\s+table|alter\s+table|create\s+(?:table|user)|exec(?:ute)?\s+\w|declare\s+@|shutdown\b|select\s.+?\bfrom\b)',
				// Error-based extraction and encoded strings.
				'sqli-008' => '\b(?:extractvalue|updatexml)\s*\(\s*[^,]{0,40},\s*(?:concat|0x|char|\(\s*select)|\bexp\s*\(\s*\~\s*\(|\b(?:concat(?:_ws)?|group_concat)\s*\(\s*(?:0x[0-9a-f]+|char\s*\(|@@|\(?\s*select\b)|\bchar\s*\(\s*\d+(?:\s*,\s*\d+){3,}\s*\)|@@(?:version|datadir|hostname|basedir)\b',
				// Boolean and nested subqueries.
				'sqli-009' => '\(\s*select\s+(?:count\s*\(|\*\s+from|\d+\s*(?:from\b|\*|,)|@@|sleep\s*\(|concat|char\s*\(|substr(?:ing)?\s*\(|ascii\s*\(|if\s*\(|case\s+when)|\b(?:ascii|ord|substr|substring|mid|length)\s*\(\s*\(\s*select\b',
				// Column counting and procedure probes.
				'sqli-010' => $q . '\s*\)*\s*(?:order|group)\s+by\s+\d+\s*(?:--|#|$)|\bprocedure\s+analyse\s*\(',
			),
			'xss'       => array(
				'xss-001' => '<\s*/?\s*script\b',
				// An event handler inside a tag.
				'xss-002' => '<[a-z!/][^>]{0,500}?[\s/"\'`]on[a-z]{3,}\s*=',
				// A script URL in an attribute, or a script URL that calls something.
				'xss-003' => '(?:href|src|action|formaction|xlink:href|data|background|lowsrc|poster|srcset)\s*=\s*[\'"`]?\s*(?:j\s*a\s*v\s*a|v\s*b|l\s*i\s*v\s*e)\s*s\s*c\s*r\s*i\s*p\s*t\s*:|(?:java|vb)script\s*:\s*[\w$.\[\]\'"]+\s*[(`]|\bdata\s*:\s*text/html\s*[;,]',
				// Tags that load other documents or code.
				'xss-004' => '<\s*(?:iframe|frame|frameset|object|embed|applet|base|portal)\b|<\s*meta\b[^>]{0,200}http-equiv|<\s*link\b[^>]{0,200}rel\s*=\s*[\'"]?\s*import',
				// Style and srcdoc tricks.
				'xss-005' => '\bsrcdoc\s*=|\bstyle\s*=[^>]{0,300}(?:expression\s*\(|url\s*\(\s*[\'"]?\s*javascript:|behavior\s*:)|-moz-binding\s*:',
				// The usual proof-of-concept calls.
				'xss-006' => '\b(?:alert|prompt|confirm)\s*(?:\(|`)\s*(?:[\'"`]?\s*(?:xss|document\.|window\.)|\d|document\.|string\.fromcharcode)|\beval\s*\(\s*(?:atob|unescape|string\.fromcharcode|location|name)\b',
			),
			'traversal' => array(
				'trav-001' => '(?:\.\.[/\\\\]){2,}|(?:^|[/\\\\=])\.\.[/\\\\].{0,200}?(?:wp-config|etc[/\\\\]passwd|\.env\b|\.htaccess|\.git\b|win\.ini|boot\.ini|proc[/\\\\]self)',
				'trav-002' => '(?<![a-z0-9])(?:php|phar|zip|compress\.zlib|compress\.bzip2|expect|glob|ogg|rar|ssh2(?:\.\w+)?)://|(?<![a-z0-9])(?:file:///|data://)',
				// trav-003 is the null byte, checked outside the regex.
				'trav-004' => '(?:^|[^\w.])/?(?:etc/(?:passwd|shadow|group|issue)\b|proc/(?:self|\d+)/(?:environ|cmdline|fd)\b|windows[/\\\\]win\.ini\b|boot\.ini\b)',
				'trav-005' => '^[^\s]*wp-config\.php$',
			),
			'rfi'       => array(
				'rfi-001' => '^(?:https?|ftps?)://\S+?\.(?:txt|php\d?|phtml|inc|gif|jpe?g|png)\?+$',
				// rfi-002 is a remote URL in an include-style parameter, checked outside the regex.
				'rfi-003' => '\ballow_url_include\b|\bauto_(?:prepend|append)_file\b',
			),
		);
	}

	/**
	 * Literal strings a normalized value has to hold before a rule can match,
	 * by rule id. null means the rule always runs. Long values (a block
	 * editor body) skip every rule whose needles are absent, which keeps a
	 * 30 KB body well under a millisecond.
	 *
	 * @return array id => string[]|null.
	 */
	public static function needles() {
		return array(
			'sqli-001' => array( 'union' ),
			'sqli-002' => array( 'union' ),
			'sqli-003' => array( 'sleep', 'benchmark', 'waitfor', 'dbms_pipe' ),
			'sqli-004' => array( 'information_schema', 'mysql.', 'load_file', 'outfile', 'dumpfile', 'sys.', 'pg_catalog', 'pg_shadow', 'sqlite_master' ),
			'sqli-005' => null,
			'sqli-006' => array( '--', '#', '/*' ),
			'sqli-007' => array( ';' ),
			'sqli-008' => array( 'extractvalue', 'updatexml', 'exp', 'concat', 'char', '@@' ),
			'sqli-009' => array( 'select' ),
			'sqli-010' => array( 'by', 'analyse' ),
			'xss-001'  => array( 'script' ),
			'xss-002'  => array( '=' ),
			'xss-003'  => array( ':' ),
			'xss-004'  => array( '<' ),
			'xss-005'  => array( 'srcdoc', 'style', 'binding' ),
			'xss-006'  => array( 'alert', 'prompt', 'confirm', 'eval' ),
			'trav-001' => array( '..' ),
			'trav-002' => array( 'php://', 'phar://', 'zip://', 'compress.', 'expect://', 'glob://', 'ogg://', 'rar://', 'ssh2', 'file:///', 'data://' ),
			'trav-004' => array( 'etc/', 'proc/', 'win.ini', 'boot.ini' ),
			'trav-005' => array( 'wp-config' ),
			'rfi-001'  => null,
			'rfi-003'  => array( 'allow_url', 'auto_' ),
		);
	}

	/**
	 * Request-level rules on the URI path and the user agent.
	 *
	 * @return array id => pattern.
	 */
	public static function request_rules() {
		return array(
			'probe-001' => '(?:^|/)\.(?:env(?:\.[\w-]+)?|git|svn|hg|bzr|ds_store|aws|ssh|htpasswd|npmrc|docker|vscode|idea)(?:/|$)',
			'probe-002' => '/wp-config\.php(?:[\~#]|[._-][\w.\~-]*)$|/wp-config[._-](?:bak|old|orig|save|swp|txt|backup|copy|1)\b',
			'probe-003' => '/(?:debug|error|errors|php_errors?)\.log$|/error_log$|/[\w.-]+\.(?:sql|sql\.(?:gz|zip|bz2)|mdb|sqlite3?)$',
			'bot-001'   => 'sqlmap|wpscan|nikto|nessus|openvas|acunetix|netsparker|havij|w3af|dirbuster|gobuster|\bdirb\b|wfuzz|fuzz faster u fool|\bnuclei\b|masscan|zgrab|nmap scripting engine|\bzmeu\b|morfeus|fimap|commix|jaeles|arachni|\bparos\b|webinspect|appscan|\bhydra\b|whatweb|joomscan|feroxbuster|\bffuf\b|xsstrike|cmsmap|blackwidow',
		);
	}

	/**
	 * Parameter names a remote include rides in (rfi-002).
	 */
	const INCLUDE_PARAMS = '/^(?:file|path|template|include|inc|dir|doc|document|folder|root|load|abspath|mosconfig_absolute_path)$/';

	/**
	 * Field names never inspected: passwords are hashed, never queried, and
	 * may hold any character.
	 */
	const SKIP_PARAMS = '/^(?:pwd|pass|pass1|pass2|password|passwd|user_pass|new_password|password_1|password_2|password_current|account_password|post_password|pass1-text|confirm_password)$/';

	/* ---------- run ---------- */

	/**
	 * Match one sanitized request.
	 *
	 * @param array $config  enabled, mode, rules (category => bool), exclusions,
	 *                       allowlist (parsed ranges), disable_xmlrpc, host, and
	 *                       is_local_host (a callable that says whether a domain
	 *                       belongs to this network).
	 * @param array $request uri, method, type (Content-Type), ua, ip,
	 *                       server_ip, get, post, cookie, files, and body (a
	 *                       callable that returns the raw JSON body).
	 * @return array Verdict, see the file docblock.
	 */
	public static function run( array $config, array $request ) {
		self::$truncated      = false;
		self::$leaves         = 0;
		self::$inspected      = 0;
		self::$budget_reached = false;

		$request = array_merge(
			array(
				'uri'       => '/',
				'type'      => '',
				'ua'        => '',
				'ip'        => '',
				'server_ip' => '',
				'get'       => array(),
				'post'      => array(),
				'cookie'    => array(),
				'files'     => array(),
				'body'      => null,
			),
			$request
		);
		$verdict = array(
			'action'   => 'allow',
			'reason'   => '',
			'rule'     => '',
			'category' => '',
			'field'    => '',
			'match'    => '',
			'ip'       => (string) $request['ip'],
			'notes'    => array(),
		);
		if ( empty( $config['enabled'] ) ) {
			$verdict['reason'] = 'off';
			return $verdict;
		}
		$block_action = isset( $config['mode'] ) && 'block' === $config['mode'] ? 'block' : 'monitor';
		$ip           = (string) $request['ip'];
		$get          = $request['get'];
		$post         = $request['post'];
		$cookie       = $request['cookie'];
		$files        = $request['files'];
		$ua           = (string) $request['ua'];

		// 1. The allowlist always wins.
		if ( ! empty( $config['allowlist'] ) && '' !== $ip && self::ip_in( $ip, $config['allowlist'] ) ) {
			$verdict['reason'] = 'allowlist';
			return $verdict;
		}

		$uri   = (string) $request['uri'];
		$qpos  = strpos( $uri, '?' );
		$path  = false === $qpos ? $uri : substr( $uri, 0, $qpos );
		$npath = self::normalize( $path );
		$rules = isset( $config['rules'] ) && is_array( $config['rules'] ) ? $config['rules'] : array();

		// 2. WordPress's own cron loopback is never inspected.
		if ( '/wp-cron.php' === substr( $npath, -12 ) && self::is_loopback( $ip, (string) $request['server_ip'] ) ) {
			$verdict['reason'] = 'cron_loopback';
			return $verdict;
		}

		$exclusions = self::exclusions_for( $config, $npath );

		// 3. XML-RPC, when the owner turned it off.
		if ( ! empty( $rules['xmlrpc'] ) && ! empty( $config['disable_xmlrpc'] ) && '/xmlrpc.php' === substr( $npath, -11 ) && ! self::excluded( $exclusions, 'xmlrpc-001', 'xmlrpc', '' ) ) {
			return self::hit( $verdict, $block_action, 'xmlrpc-001', 'xmlrpc', 'uri', $path );
		}

		$req = self::request_rules();
		// 4. Probes for secrets routed to PHP.
		if ( ! empty( $rules['probes'] ) && '' !== $npath && '/' !== $npath ) {
			foreach ( array( 'probe-001', 'probe-002', 'probe-003' ) as $id ) {
				if ( preg_match( '~' . $req[ $id ] . '~', $npath, $m ) && ! self::excluded( $exclusions, $id, 'probes', '' ) ) {
					return self::hit( $verdict, $block_action, $id, 'probes', 'uri', $m[0] );
				}
			}
		}

		// 5. Scanner user agents.
		if ( ! empty( $rules['bad_bots'] ) && '' !== $ua && preg_match( '~' . $req['bot-001'] . '~i', $ua, $m ) && ! self::excluded( $exclusions, 'bot-001', 'bad_bots', '' ) ) {
			return self::hit( $verdict, $block_action, 'bot-001', 'bad_bots', 'ua', $m[0] );
		}

		// 6. Content rules.
		$cats = array();
		foreach ( array( 'sqli', 'xss', 'traversal', 'rfi' ) as $cat ) {
			if ( ! empty( $rules[ $cat ] ) ) {
				$cats[] = $cat;
			}
		}
		if ( $cats ) {
			$ctx = array(
				'cats'       => $cats,
				'exclusions' => $exclusions,
				'rfi'        => in_array( 'rfi', $cats, true ),
				'trav'       => in_array( 'traversal', $cats, true ),
				'host'       => isset( $config['host'] ) ? (string) $config['host'] : '',
				'local'      => isset( $config['is_local_host'] ) && is_callable( $config['is_local_host'] ) ? $config['is_local_host'] : null,
			);
			if ( '/' !== $path ) {
				$r = self::scan_value( $ctx, 'uri', '', $path, false );
				if ( $r ) {
					return self::hit( $verdict, $block_action, $r[0], $r[1], 'uri', $r[2] );
				}
			}
			foreach ( array( 'query' => $get, 'post' => $post ) as $source => $values ) {
				if ( $values ) {
					$r = self::scan_array( $ctx, $source, $values );
					if ( $r ) {
						return self::hit( $verdict, $block_action, $r[0], $r[1], $r[3], $r[2] );
					}
				}
			}
			if ( empty( $post ) && false !== strpos( strtolower( (string) $request['type'] ), 'json' ) && is_callable( $request['body'] ) ) {
				$raw = call_user_func( $request['body'] );
				$r   = is_string( $raw ) && '' !== $raw ? self::scan_json( $ctx, $raw ) : null;
				if ( $r ) {
					return self::hit( $verdict, $block_action, $r[0], $r[1], $r[3], $r[2] );
				}
			}
			if ( '' !== $ua ) {
				$r = self::scan_value( $ctx, 'ua', '', $ua, false );
				if ( $r ) {
					return self::hit( $verdict, $block_action, $r[0], $r[1], 'ua', $r[2] );
				}
			}
			if ( $cookie && in_array( 'sqli', $cats, true ) ) {
				$sctx         = $ctx;
				$sctx['cats'] = array( 'sqli' );
				$sctx['rfi']  = false;
				$sctx['trav'] = false;
				foreach ( $cookie as $name => $value ) {
					// PHP turns a cookie named a[b] into an array.
					$value = is_array( $value ) ? implode( "\n", self::flatten( $value ) ) : $value;
					if ( is_string( $value ) && '' !== $value ) {
						$r = self::scan_value( $sctx, 'cookie', (string) $name, $value, false );
						if ( $r ) {
							return self::hit( $verdict, $block_action, $r[0], $r[1], 'cookie:' . $name, $r[2] );
						}
					}
				}
			}
		}

		// 7. PHP files in an upload.
		if ( ! empty( $rules['php_upload'] ) && $files ) {
			$r = self::check_files( $files, $exclusions );
			if ( $r ) {
				return self::hit( $verdict, $block_action, $r[0], 'php_upload', $r[1], $r[2] );
			}
		}

		if ( self::$truncated ) {
			$verdict['notes'][] = 'inspection_truncated';
		}
		if ( self::$budget_reached ) {
			$verdict['notes'][] = 'inspection_budget_reached';
		}
		return $verdict;
	}

	/**
	 * Fill a verdict for a match.
	 *
	 * @param array  $verdict  Verdict so far.
	 * @param string $action   block or monitor.
	 * @param string $rule     Rule id.
	 * @param string $category Category.
	 * @param string $field    Field.
	 * @param string $match    Matched text.
	 * @return array
	 */
	private static function hit( array $verdict, $action, $rule, $category, $field, $match ) {
		$verdict['action']   = $action;
		$verdict['rule']     = $rule;
		$verdict['category'] = $category;
		$verdict['field']    = $field;
		$verdict['match']    = substr( (string) $match, 0, 120 );
		if ( self::$truncated ) {
			$verdict['notes'][] = 'inspection_truncated';
		}
		if ( self::$budget_reached ) {
			$verdict['notes'][] = 'inspection_budget_reached';
		}
		return $verdict;
	}

	/* ---------- content scanning ---------- */

	/**
	 * Scan a JSON body: decoded whole to WordPress's depth (WordPress decodes
	 * the same body anyway, so nothing hides past a size cap), then walked
	 * like a form. A body too deep to decode is an anomaly (anomaly-002). A
	 * body that isn't valid JSON is scanned as text.
	 *
	 * @param array  $ctx Scan context.
	 * @param string $raw Raw body.
	 * @return array|null array( rule, category, match, field ) or null.
	 */
	private static function scan_json( array $ctx, $raw ) {
		$json = json_decode( $raw, true, self::JSON_DEPTH );
		$json = Perdita_Core_Firewall::clean_values( $json );
		if ( is_array( $json ) ) {
			return self::scan_array( $ctx, 'json', $json );
		}
		if ( null === $json && JSON_ERROR_DEPTH === json_last_error() ) {
			if ( self::excluded( $ctx['exclusions'], 'anomaly-002', 'anomaly', '' ) ) {
				self::$truncated = true;
				return null;
			}
			return array( 'anomaly-002', 'anomaly', 'json deeper than ' . self::JSON_DEPTH, 'json:' );
		}
		if ( is_string( $json ) ) {
			$r = self::scan_value( $ctx, 'json', '', $json, true );
			return $r ? array( $r[0], $r[1], $r[2], 'json:' ) : null;
		}
		if ( null !== $json || JSON_ERROR_NONE === json_last_error() ) {
			return null;
		}
		$r = self::scan_value( $ctx, 'json', '', Perdita_Core_Firewall::clean_text( $raw ), false );
		return $r ? array( $r[0], $r[1], $r[2], 'json:' ) : null;
	}

	/**
	 * Scan request values, nested to any depth, without recursion. Every
	 * value walked counts toward LEAF_CAP, and a request past the cap is an
	 * anomaly (anomaly-001) instead of a silent pass.
	 *
	 * @param array  $ctx    Scan context.
	 * @param string $source query, post, or json.
	 * @param array  $values Values.
	 * @return array|null array( rule, category, match, field ) or null.
	 */
	private static function scan_array( array $ctx, $source, array $values ) {
		foreach ( $values as $name => $value ) {
			$name = (string) $name;
			if ( ++self::$leaves > self::LEAF_CAP ) {
				return self::over_leaf_cap( $ctx, $source, $name );
			}
			if ( preg_match( self::SKIP_PARAMS, $name ) ) {
				continue;
			}
			if ( '' !== $name && strspn( $name, self::SAFE_CHARS . '[]' ) !== strlen( $name ) ) {
				$r = self::scan_value( $ctx, $source, $name, $name, false );
				if ( $r ) {
					return array( $r[0], $r[1], $r[2], $source . ':' . $name );
				}
			}
			if ( is_array( $value ) ) {
				$stack = array( $value );
				while ( $stack ) {
					foreach ( array_pop( $stack ) as $key => $child ) {
						if ( ++self::$leaves > self::LEAF_CAP ) {
							return self::over_leaf_cap( $ctx, $source, $name );
						}
						if ( is_string( $key ) && preg_match( self::SKIP_PARAMS, $key ) ) {
							continue;
						}
						if ( is_array( $child ) ) {
							$stack[] = $child;
							continue;
						}
						if ( ! is_string( $child ) ) {
							continue;
						}
						$r = self::scan_value( $ctx, $source, $name, $child, true );
						if ( $r ) {
							return array( $r[0], $r[1], $r[2], $source . ':' . $name );
						}
					}
				}
				continue;
			}
			$r = is_scalar( $value ) ? self::scan_value( $ctx, $source, $name, (string) $value, true ) : null;
			if ( $r ) {
				return array( $r[0], $r[1], $r[2], $source . ':' . $name );
			}
		}
		return null;
	}

	/**
	 * The anomaly-001 result for a request past LEAF_CAP, or null (with the
	 * truncated note) when an owner's exclusion covers it.
	 *
	 * @param array  $ctx    Scan context.
	 * @param string $source Source.
	 * @param string $name   Top-level parameter name.
	 * @return array|null
	 */
	private static function over_leaf_cap( array $ctx, $source, $name ) {
		if ( self::excluded( $ctx['exclusions'], 'anomaly-001', 'anomaly', $name ) ) {
			self::$truncated = true;
			return null;
		}
		return array( 'anomaly-001', 'anomaly', 'more than ' . self::LEAF_CAP . ' values', $source . ':' . $name );
	}

	/**
	 * Scan one value against the enabled content categories.
	 *
	 * @param array  $ctx      Scan context.
	 * @param string $source   uri, ua, query, post, json, cookie.
	 * @param string $param    Top-level parameter name, or ''.
	 * @param string $value    Raw value.
	 * @param bool   $is_param Whether the value is a parameter value (rfi-002, trav-005 apply).
	 * @return array|null array( rule, category, match ) or null.
	 */
	private static function scan_value( array $ctx, $source, $param, $value, $is_param ) {
		$len = strlen( $value );
		if ( $len < 3 ) {
			return null;
		}
		$left = self::INSPECT_BUDGET - self::$inspected;
		if ( $len <= $left ) {
			self::$inspected += $len;
			return self::scan_piece( $ctx, $source, $param, $value, $is_param );
		}
		self::$budget_reached = true;
		$head                 = max( $left, self::LEAN_CAP );
		$tail                 = self::LEAN_CAP;
		if ( $len <= $head + $tail ) {
			self::$inspected += $len;
			return self::scan_piece( $ctx, $source, $param, $value, $is_param );
		}
		// The head and the tail, each scanned on its own. Rules anchored to
		// the start of a value skip the tail. The bytes between them go
		// uninspected, so the value is an anomaly unless a rule matched.
		self::$inspected += $head + $tail;
		$r                = self::scan_piece( $ctx, $source, $param, substr( $value, 0, $head ), $is_param );
		if ( ! $r ) {
			$r = self::scan_piece( $ctx, $source, $param, substr( $value, -$tail ), false );
		}
		if ( $r ) {
			return $r;
		}
		if ( self::excluded( $ctx['exclusions'], 'anomaly-003', 'anomaly', $param ) ) {
			self::$truncated = true;
			return null;
		}
		return array( 'anomaly-003', 'anomaly', ( $len - $head - $tail ) . ' bytes uninspected past ' . self::INSPECT_BUDGET );
	}

	/**
	 * Scan one piece of a value (all of it, or its head or tail).
	 *
	 * @param array  $ctx      Scan context.
	 * @param string $source   Source.
	 * @param string $param    Top-level parameter name, or ''.
	 * @param string $value    Raw piece.
	 * @param bool   $is_param Whether parameter-only rules apply.
	 * @return array|null array( rule, category, match ) or null.
	 */
	private static function scan_piece( array $ctx, $source, $param, $value, $is_param ) {
		$len = strlen( $value );
		if ( $ctx['trav'] && false !== strpos( $value, self::NULL_MARK ) && ! self::excluded( $ctx['exclusions'], 'trav-003', 'traversal', $param ) ) {
			return array( 'trav-003', 'traversal', 'null byte' );
		}
		// A value of plain words, digits, and simple punctuation can only be
		// an attack when it names UNION or INFORMATION_SCHEMA.
		if ( strspn( $value, self::SAFE_CHARS ) === $len && false === stripos( $value, 'union' ) && false === stripos( $value, 'information_schema' ) ) {
			return null;
		}
		$norm = self::normalize( $value );
		if ( $ctx['rfi'] && $is_param && '' !== $param && preg_match( self::INCLUDE_PARAMS, strtolower( $param ) ) && preg_match( '~^\s*(?:(?:https?|ftps?)://([^/\s?#:]+)|\\\\\\\\[^\\\\]+)~', $norm, $m ) ) {
			$host = isset( $m[1] ) ? $m[1] : '';
			// On a network, a URL to any of its sites is local too.
			if ( ( '' === $host || ( $host !== $ctx['host'] && ( null === $ctx['local'] || ! call_user_func( $ctx['local'], strtolower( $host ) ) ) ) ) && ! self::excluded( $ctx['exclusions'], 'rfi-002', 'rfi', $param ) ) {
				return array( 'rfi-002', 'rfi', $m[0] );
			}
		}
		if ( $len > 256 ) {
			return self::scan_long( $ctx, $param, $norm, $is_param );
		}
		$skip = array();
		for ( $i = 0; $i < 8; $i++ ) {
			$re = self::regex( $ctx['cats'], $skip, $is_param );
			if ( '' === $re || ! preg_match( $re, $norm, $m ) || empty( $m['MARK'] ) ) {
				return null;
			}
			$id  = $m['MARK'];
			$cat = self::category_of( $id );
			if ( ! self::excluded( $ctx['exclusions'], $id, $cat, $param ) ) {
				return array( $id, $cat, $m[0] );
			}
			$skip[] = $id;
		}
		return null;
	}

	/**
	 * Scan a long normalized value one rule at a time, skipping each rule
	 * whose needles it doesn't hold.
	 *
	 * @param array  $ctx      Scan context.
	 * @param string $param    Parameter name.
	 * @param string $norm     Normalized value.
	 * @param bool   $is_param Whether parameter-only rules apply.
	 * @return array|null array( rule, category, match ) or null.
	 */
	private static function scan_long( array $ctx, $param, $norm, $is_param ) {
		static $needles = null;
		if ( null === $needles ) {
			$needles = self::needles();
		}
		$all = self::rules();
		foreach ( $ctx['cats'] as $cat ) {
			if ( ! isset( $all[ $cat ] ) ) {
				continue;
			}
			foreach ( $all[ $cat ] as $id => $pattern ) {
				if ( ! $is_param && ( 'trav-005' === $id || 'rfi-001' === $id ) ) {
					continue;
				}
				if ( isset( $needles[ $id ] ) ) {
					$found = false;
					foreach ( $needles[ $id ] as $needle ) {
						if ( false !== strpos( $norm, $needle ) ) {
							$found = true;
							break;
						}
					}
					if ( ! $found ) {
						continue;
					}
				}
				if ( preg_match( '~' . $pattern . '~s', $norm, $m ) && ! self::excluded( $ctx['exclusions'], $id, $cat, $param ) ) {
					return array( $id, $cat, $m[0] );
				}
			}
		}
		return null;
	}

	/**
	 * The combined regex for a set of categories, each rule tagged with its id.
	 *
	 * @param string[] $cats     Categories.
	 * @param string[] $skip     Rule ids to leave out (excluded for this field).
	 * @param bool     $is_param Whether parameter-only rules apply.
	 * @return string
	 */
	private static function regex( array $cats, array $skip, $is_param ) {
		$key = implode( ',', $cats ) . '|' . implode( ',', $skip ) . '|' . ( $is_param ? 1 : 0 );
		if ( isset( self::$regex[ $key ] ) ) {
			return self::$regex[ $key ];
		}
		$all   = self::rules();
		$parts = array();
		foreach ( $cats as $cat ) {
			if ( ! isset( $all[ $cat ] ) ) {
				continue;
			}
			foreach ( $all[ $cat ] as $id => $pattern ) {
				if ( in_array( $id, $skip, true ) || ( ! $is_param && 'trav-005' === $id ) || ( ! $is_param && 'rfi-001' === $id ) ) {
					continue;
				}
				$parts[] = '(?:' . $pattern . ')(*MARK:' . $id . ')';
			}
		}
		self::$regex[ $key ] = $parts ? '~' . implode( '|', $parts ) . '~s' : '';
		return self::$regex[ $key ];
	}

	/**
	 * Category of a rule id.
	 *
	 * @param string $id Rule id.
	 * @return string
	 */
	public static function category_of( $id ) {
		$map = array(
			'sqli'    => 'sqli',
			'xss'     => 'xss',
			'trav'    => 'traversal',
			'rfi'     => 'rfi',
			'upload'  => 'php_upload',
			'bot'     => 'bad_bots',
			'probe'   => 'probes',
			'xmlrpc'  => 'xmlrpc',
			'anomaly' => 'anomaly',
		);
		$prefix = strtok( (string) $id, '-' );
		return isset( $map[ $prefix ] ) ? $map[ $prefix ] : '';
	}

	/**
	 * Decode and fold a value once: URL encoding (twice when the first pass
	 * leaves %XX behind, which is how %2527 hides a quote), numeric and named
	 * HTML entities, SQL comments (MySQL's /*!50000 version comments keep
	 * their content), then lower case.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function normalize( $value ) {
		$value = (string) $value;
		if ( false !== strpos( $value, '%' ) ) {
			$value = rawurldecode( $value );
			if ( false !== strpos( $value, '%' ) && preg_match( '/%[0-9a-fA-F]{2}/', $value ) ) {
				$value = rawurldecode( $value );
			}
		}
		if ( false !== strpos( $value, '&' ) ) {
			if ( false !== strpos( $value, '&#' ) ) {
				$value = preg_replace_callback(
					'/&#(x?)([0-9a-f]{1,8});?/i',
					function ( $m ) {
						$n = '' === $m[1] ? (int) $m[2] : hexdec( $m[2] );
						return $n > 0 && $n < 128 ? chr( $n ) : ' ';
					},
					$value
				);
			}
			$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		if ( false !== strpos( $value, '/*' ) ) {
			$value = preg_replace( array( '~/\*!\d*~', '~/\*.*?\*/~s', '~\*/~' ), ' ', $value );
		}
		return strtolower( $value );
	}

	/**
	 * Uploaded files: a PHP-like file name (upl-001) or PHP open tags in the
	 * first 2 KB of the file (upl-002).
	 *
	 * @param array $files      $_FILES.
	 * @param array $exclusions Exclusions for this path.
	 * @return array|null array( rule, field, match ).
	 */
	private static function check_files( array $files, array $exclusions ) {
		foreach ( $files as $param => $file ) {
			if ( ! is_array( $file ) || ! isset( $file['name'] ) ) {
				continue;
			}
			$flat_names = self::flatten( (array) $file['name'] );
			$flat_tmps  = isset( $file['tmp_name'] ) ? self::flatten( (array) $file['tmp_name'] ) : array();
			foreach ( $flat_names as $i => $name ) {
				$name = strtolower( trim( (string) $name ) );
				if ( '' === $name ) {
					continue;
				}
				if ( ( preg_match( '~\.(?:php\d*|phtml|pht|phar|phps|pgif|shtml|asp|aspx|jsp|cgi)(?:[.\s]|$)|(?:^|/)\.(?:htaccess|user\.ini)$~', $name ) || false !== strpos( $name, self::NULL_MARK ) ) && ! self::excluded( $exclusions, 'upload-001', 'php_upload', (string) $param ) ) {
					return array( 'upload-001', 'file:' . $param, $name );
				}
				$tmp = isset( $flat_tmps[ $i ] ) ? (string) $flat_tmps[ $i ] : '';
				if ( '' !== $tmp && is_file( $tmp ) && is_readable( $tmp ) ) {
					$head = (string) file_get_contents( $tmp, false, null, 0, 2048 );
					if ( preg_match( '~<\?(?:php\b|=)~i', $head ) && ! self::excluded( $exclusions, 'upload-002', 'php_upload', (string) $param ) ) {
						return array( 'upload-002', 'file:' . $param, $name );
					}
				}
			}
		}
		return null;
	}

	/* ---------- exclusions ---------- */

	/**
	 * The exclusions whose path covers this path, plus the built-in ones.
	 *
	 * @param array  $config Config.
	 * @param string $npath  Normalized path.
	 * @return array
	 */
	private static function exclusions_for( array $config, $npath ) {
		$out = self::builtin_exclusions( $npath );
		if ( empty( $config['exclusions'] ) || ! is_array( $config['exclusions'] ) ) {
			return $out;
		}
		foreach ( $config['exclusions'] as $ex ) {
			if ( ! is_array( $ex ) || empty( $ex['rule'] ) ) {
				continue;
			}
			if ( self::path_covers( isset( $ex['path'] ) ? (string) $ex['path'] : '', $npath ) ) {
				$out[] = $ex;
			}
		}
		return $out;
	}

	/**
	 * Whether an exclusion path covers a request path, on a segment
	 * boundary: /wp-json/my-plugin covers /wp-json/my-plugin and
	 * /wp-json/my-plugin/v1, never /wp-json/my-plugin-other.
	 *
	 * @param string $prefix Exclusion path, '' for every path.
	 * @param string $npath  Normalized request path.
	 * @return bool
	 */
	public static function path_covers( $prefix, $npath ) {
		$prefix = rtrim( strtolower( (string) $prefix ), '/' );
		if ( '' === $prefix ) {
			return true;
		}
		$npath = (string) $npath;
		return $npath === $prefix || 0 === strpos( $npath, $prefix . '/' );
	}

	/**
	 * An exclusion path in the one form the engine compares: no query or
	 * fragment, URL decoded, lower case, one leading slash, no repeated
	 * slashes or dot segments, and no trailing slash ('/' stays '/').
	 *
	 * @param string $path Path as typed or logged.
	 * @return string
	 */
	public static function exclusion_path( $path ) {
		$path = (string) $path;
		$path = substr( $path, 0, strcspn( $path, '?#' ) );
		$path = strtolower( rawurldecode( $path ) );
		$path = (string) preg_replace( '~[^\w/.\~@+-]~', '', $path );
		$keep = array();
		foreach ( explode( '/', $path ) as $seg ) {
			if ( '' !== $seg && '.' !== $seg && '..' !== $seg ) {
				$keep[] = $seg;
			}
		}
		return '/' . implode( '/', $keep );
	}

	/**
	 * Exclusions every site gets. The search parameter s and the comment
	 * field on wp-comments-post.php carry prose about code and security, so
	 * they skip the traversal and rfi categories and the sqli-005 tautology
	 * rule. UNION, stacked-query, and time-delay rules still apply.
	 *
	 * @param string $npath Normalized request path.
	 * @return array
	 */
	public static function builtin_exclusions( $npath ) {
		$out = array();
		foreach ( array( 'traversal', 'rfi', 'sqli-005' ) as $rule ) {
			$out[] = array(
				'rule'  => $rule,
				'path'  => '',
				'param' => 's',
			);
		}
		if ( '/wp-comments-post.php' === substr( (string) $npath, -21 ) ) {
			foreach ( array( 'traversal', 'rfi', 'sqli-005' ) as $rule ) {
				$out[] = array(
					'rule'  => $rule,
					'path'  => '',
					'param' => 'comment',
				);
			}
		}
		return $out;
	}

	/**
	 * Whether an exclusion covers a rule (by id or category) for a parameter.
	 *
	 * @param array  $exclusions Exclusions for this path.
	 * @param string $id         Rule id.
	 * @param string $category   Category.
	 * @param string $param      Parameter name, or '' for the URI and user agent.
	 * @return bool
	 */
	private static function excluded( array $exclusions, $id, $category, $param ) {
		foreach ( $exclusions as $ex ) {
			if ( $ex['rule'] !== $id && $ex['rule'] !== $category ) {
				continue;
			}
			$p = isset( $ex['param'] ) ? (string) $ex['param'] : '';
			if ( '' === $p || $p === $param ) {
				return true;
			}
		}
		return false;
	}

	/* ---------- addresses ---------- */

	/**
	 * Parse a list of addresses and CIDR blocks for ip_in().
	 *
	 * @param string[] $list Addresses or CIDR blocks, IPv4 or IPv6.
	 * @return array array( 'v4' => list of array( start, end ), 'v6' => list of array( hex network, bits ) ).
	 */
	public static function parse_ranges( $list ) {
		$out = array(
			'v4' => array(),
			'v6' => array(),
		);
		foreach ( (array) $list as $item ) {
			if ( ! is_string( $item ) ) {
				continue;
			}
			$parts = explode( '/', trim( $item ), 2 );
			$bin   = false !== filter_var( $parts[0], FILTER_VALIDATE_IP ) ? inet_pton( $parts[0] ) : false;
			if ( false === $bin ) {
				continue;
			}
			$max = strlen( $bin ) * 8;
			if ( isset( $parts[1] ) && ( '' === $parts[1] || ! ctype_digit( $parts[1] ) || (int) $parts[1] > $max ) ) {
				continue;
			}
			$bits = isset( $parts[1] ) ? (int) $parts[1] : $max;
			if ( 4 === strlen( $bin ) ) {
				$start = ip2long( $parts[0] );
				$mask  = 0 === $bits ? 0 : ( ( 0xFFFFFFFF << ( 32 - $bits ) ) & 0xFFFFFFFF );
				$start = $start & $mask;
				$out['v4'][] = array( $start, $start | ( ~$mask & 0xFFFFFFFF ) );
			} else {
				$out['v6'][] = array( bin2hex( $bin ), $bits );
			}
		}
		return $out;
	}

	/**
	 * Whether an address falls in parsed ranges.
	 *
	 * @param string $ip     Address.
	 * @param array  $ranges From parse_ranges().
	 * @return bool
	 */
	public static function ip_in( $ip, $ranges ) {
		if ( ! is_array( $ranges ) ) {
			return false;
		}
		if ( false === strpos( $ip, ':' ) ) {
			if ( empty( $ranges['v4'] ) ) {
				return false;
			}
			$long = ip2long( $ip );
			if ( false === $long ) {
				return false;
			}
			foreach ( $ranges['v4'] as $r ) {
				if ( $long >= $r[0] && $long <= $r[1] ) {
					return true;
				}
			}
			return false;
		}
		if ( empty( $ranges['v6'] ) ) {
			return false;
		}
		$bin = false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? inet_pton( $ip ) : false;
		if ( false === $bin || 16 !== strlen( $bin ) ) {
			return false;
		}
		foreach ( $ranges['v6'] as $r ) {
			$net  = hex2bin( $r[0] );
			$bits = (int) $r[1];
			$full = intdiv( $bits, 8 );
			if ( substr( $net, 0, $full ) !== substr( $bin, 0, $full ) ) {
				continue;
			}
			$rest = $bits % 8;
			if ( 0 === $rest ) {
				return true;
			}
			$mask = chr( ( 0xff << ( 8 - $rest ) ) & 0xff );
			if ( ( $net[ $full ] & $mask ) === ( $bin[ $full ] & $mask ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the address is this server talking to itself.
	 *
	 * @param string $ip        Visitor address.
	 * @param string $server_ip The server's own address, or ''.
	 * @return bool
	 */
	private static function is_loopback( $ip, $server_ip ) {
		return '::1' === $ip || 0 === strpos( $ip, '127.' ) || ( '' !== $ip && $server_ip === $ip );
	}

	/**
	 * Flatten nested values to a list of strings.
	 *
	 * @param array $values Values.
	 * @return string[]
	 */
	private static function flatten( array $values ) {
		$out = array();
		array_walk_recursive(
			$values,
			static function ( $v ) use ( &$out ) {
				if ( is_scalar( $v ) ) {
					$out[] = (string) $v;
				}
			}
		);
		return $out;
	}
}
