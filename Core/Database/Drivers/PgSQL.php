<?php
namespace Core\Database\Drivers;

use PDO;

class PgSQL implements DriversInterface {

	private $db;

	public function __construct($host, $port, $dbname, $user, $password, $options = [])
    {
        $this->connect($host, $port, $dbname, $user, $password, $options = []);
    }

	public function connect($host, $port, $dbname, $user, $password, $options = []){
		if (empty($options)) {
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ];
        }

        // Let PDOException propagate - swallowing it here left $db null with no signal
        // to the caller, so every downstream layer (Connection, ConnectionPool, Model)
        // ended up assuming a valid PDO handle existed when it didn't.
        $this->db = new PDO("pgsql:host={$host};dbname={$dbname};port={$port}", $user, $password, $options);

        // Pin the session timezone so NOW()/CURRENT_TIMESTAMP-generated values have a
        // known, consistent source timezone regardless of the DB server's own configured
        // timezone - without this, that source is ambiguous and can differ between
        // environments.
        $this->db->exec("SET TIME ZONE 'UTC'");

        $timeout = self::webStatementTimeout(
            PHP_SAPI,
            (string) ($_SERVER['REQUEST_URI'] ?? ''),
            getenv('DB_WEB_STATEMENT_TIMEOUT')
        );
        if ($timeout !== null) {
            $this->db->exec("SET statement_timeout = '{$timeout}'");
        }
	}
	
	public function getDB() {
		if ($this->db instanceof PDO) {
			return $this->db;
		}
	}

    /**
     * Optional cap on query time for public web requests, so one slow query
     * cannot hold a PHP worker for minutes. Opt-in via DB_WEB_STATEMENT_TIMEOUT
     * (e.g. "10s", "2500ms"; a bare number is milliseconds). CLI processes and
     * /admin requests keep the server default because they legitimately run
     * long queries.
     *
     * @return string|null The validated timeout, or null when none applies
     */
    public static function webStatementTimeout(string $sapi, string $requestUri, string|false $configured): ?string
    {
        if ($sapi === 'cli' || $configured === false || preg_match('/^\d+(ms|s)?$/D', $configured) !== 1) {
            return null;
        }

        $path = (string) parse_url($requestUri, PHP_URL_PATH);

        return preg_match('#(?:^|/)admin(?:/|$)#', $path) === 1 ? null : $configured;
    }
}
