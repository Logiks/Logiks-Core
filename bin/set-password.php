<?php
/*
 * Sets (or resets) a user's password in the core database, using the framework's own password hashing.
 * Use it after installing the schema: the seeded "root" user has an empty password and cannot log in.
 *
 * Usage:
 *   php bin/set-password.php <userid>
 *
 * The password is read from the LOGIKS_NEW_PASSWORD environment variable if set, otherwise prompted for
 * (not echoed). It must satisfy PWD_MIN_LENGTH from config/security.cfg.
 */
if(PHP_SAPI!=='cli') exit("This script can only be run from the command line.\n");

define('ROOT', dirname(__DIR__).'/');

if($argc<2 || trim($argv[1])==='') {
	fwrite(STDERR, "Usage: php bin/set-password.php <userid>\n");
	exit(2);
}
$userid=trim($argv[1]);

// Minimal config access: just enough for api/helpers/pwdhash.php (reads KEY=VALUE lines of the .cfg files)
$GLOBALS['__cfg']=[];
foreach(['config/security.cfg','config/auth.cfg'] as $file) {
	if(!is_file(ROOT.$file)) continue;
	foreach(file(ROOT.$file, FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $line) {
		$line=trim($line);
		if($line==='' || $line[0]==='#' || $line[0]==='[' || strpos($line,'=')===false) continue;
		list($k,$v)=explode('=',$line,2);
		$GLOBALS['__cfg'][trim($k)]=trim($v);
	}
}
function getConfig($name,$default=false) { return isset($GLOBALS['__cfg'][$name])?$GLOBALS['__cfg'][$name]:$default; }
function setConfig($name,$value) { $GLOBALS['__cfg'][$name]=$value; }

require_once ROOT.'api/libs/logiksencryption.inc';
require_once ROOT.'api/helpers/pwdhash.php';

// Database settings
$dbFile=ROOT.'config/jsonConfig/db.json';
if(!is_file($dbFile)) {
	fwrite(STDERR, "config/jsonConfig/db.json not found. Copy db_sample.json to db.json and edit it first.\n");
	exit(1);
}
$cfg=json_decode(file_get_contents($dbFile), true);
$db=isset($cfg['GLOBALS']['core'])?$cfg['GLOBALS']['core']:null;
if(!$db || ($db['driver']??'')!=='mysqli') {
	fwrite(STDERR, "This script supports the mysqli driver for the 'core' connection.\n");
	exit(1);
}
$prefix=isset($db['prefix'])?$db['prefix']:'';
$suffix=isset($db['suffix'])?$db['suffix']:'';
$table=($prefix!==''?"{$prefix}_":'').'users'.($suffix!==''?"_{$suffix}":'');
if(!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
	fwrite(STDERR, "Invalid table prefix/suffix in db.json.\n");
	exit(1);
}

// Password
$pwd=getenv('LOGIKS_NEW_PASSWORD');
if($pwd===false || $pwd==='') {
	if(function_exists('posix_isatty') && posix_isatty(STDIN)) {
		fwrite(STDERR, "New password for '{$userid}': ");
		system('stty -echo');
		$pwd=rtrim((string)fgets(STDIN), "\r\n");
		system('stty echo');
		fwrite(STDERR, "\nRepeat password: ");
		system('stty -echo');
		$again=rtrim((string)fgets(STDIN), "\r\n");
		system('stty echo');
		fwrite(STDERR, "\n");
		if($pwd!==$again) { fwrite(STDERR, "Passwords do not match.\n"); exit(1); }
	} else {
		$pwd=rtrim((string)fgets(STDIN), "\r\n");
	}
}
$min=(int)getConfig('PWD_MIN_LENGTH', 12);
if(strlen($pwd)<$min) {
	fwrite(STDERR, "Password must be at least {$min} characters (PWD_MIN_LENGTH).\n");
	exit(1);
}

$hash=getPWDHash($pwd);
if(is_array($hash)) {
	$storedHash=$hash['hash'];
	$storedSalt=$hash['salt'];
} else {
	$storedHash=$hash;
	$storedSalt='';
}

mysqli_report(MYSQLI_REPORT_OFF);
$link=@new mysqli($db['host'], $db['user'], $db['pwd'], $db['database'], (int)($db['port']??3306));
if($link->connect_errno) {
	fwrite(STDERR, "Database connection failed: ".$link->connect_error."\n");
	exit(1);
}
$link->set_charset('utf8mb4');
$stmt=$link->prepare("UPDATE `{$table}` SET pwd=?, pwd_salt=? WHERE userid=?");
$stmt->bind_param('sss', $storedHash, $storedSalt, $userid);
$stmt->execute();
if($stmt->errno) {
	fwrite(STDERR, "Update failed: ".$stmt->error."\n");
	exit(1);
}
if($stmt->affected_rows<1) {
	// MySQL reports 0 for an unchanged row; confirm the user exists
	$chk=$link->prepare("SELECT 1 FROM `{$table}` WHERE userid=?");
	$chk->bind_param('s', $userid);
	$chk->execute();
	$chk->store_result();
	if($chk->num_rows<1) {
		fwrite(STDERR, "User '{$userid}' not found in {$table}.\n");
		exit(1);
	}
}
echo "Password updated for '{$userid}'.\n";
