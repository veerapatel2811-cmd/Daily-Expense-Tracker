<?php
/**
 * ============================================================
 * /config/database.php
 * PDO Database Connection — Expense Tracker
 * ============================================================
 * HOW TO USE in any PHP file:
 *
 *   require_once __DIR__ . '/../config/database.php';
 *   $db = Database::getInstance()->getConnection();
 *
 * Then run queries:
 *   $stmt = $db->prepare("SELECT * FROM users WHERE id = ?");
 *   $stmt->execute([$userId]);
 *   $user = $stmt->fetch();
 * ============================================================
 */

// ── Database credentials ─────────────────────────────────────
// Change these to match your local environment (XAMPP/WAMP/MAMP)
define('DB_HOST',    'localhost');
define('DB_NAME',    'expense_tracker');
define('DB_USER',    'root');       // default for XAMPP/WAMP
define('DB_PASS',    '');           // default for XAMPP (blank password)
define('DB_CHARSET', 'utf8mb4');   // supports emojis and all Unicode

// ── App-wide settings ─────────────────────────────────────────
define('APP_NAME',  'Expense Tracker');
define('APP_URL',   'http://localhost/expense_tracker'); // no trailing slash
define('APP_ROOT',  dirname(__DIR__));                  // absolute path to project root

// ── Error display (set to false on production!) ──────────────
define('APP_DEBUG', true);


/**
 * Database class — Singleton pattern
 *
 * The Singleton pattern ensures we only ever create ONE database
 * connection per page load, no matter how many files include this.
 * This saves memory and avoids "too many connections" errors.
 */
class Database
{
    /** @var Database|null The single instance of this class */
    private static ?Database $instance = null;

    /** @var PDO The actual PDO connection object */
    private PDO $connection;


    /**
     * Private constructor — prevents direct "new Database()" calls.
     * Connection is created here using PDO (PHP Data Objects).
     *
     * Why PDO instead of mysqli?
     *  - Works with multiple database types (MySQL, PostgreSQL, SQLite)
     *  - Cleaner, more consistent API
     *  - Excellent prepared statement support (prevents SQL injection)
     */
    private function __construct()
    {
        // DSN = Data Source Name — tells PDO how to connect
        $dsn = sprintf(
            'mysql:host=%s;dbname=%s;charset=%s',
            DB_HOST,
            DB_NAME,
            DB_CHARSET
        );

        // PDO options for security and performance
        $options = [
            // Throw exceptions on errors (instead of silent failures)
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,

            // Return results as associative arrays by default
            // e.g. $row['email'] instead of $row[0]
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,

            // Disable "emulated" prepared statements
            // This forces the DB to do real prepared statements
            // which is more secure against SQL injection
            PDO::ATTR_EMULATE_PREPARES   => false,

            // Keep connection alive if it drops (auto-reconnect)
            PDO::ATTR_PERSISTENT         => false,
        ];

        try {
            $this->connection = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            // In production: log the error, don't show it to users!
            if (APP_DEBUG) {
                // Development: show full error
                die('Database connection failed: ' . $e->getMessage());
            } else {
                // Production: hide details
                error_log('DB Connection Error: ' . $e->getMessage());
                die('A database error occurred. Please try again later.');
            }
        }
    }


    /**
     * Get the single instance of this class.
     * If it doesn't exist yet, creates it first.
     *
     * @return Database
     */
    public static function getInstance(): Database
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }


    /**
     * Returns the PDO connection so you can run queries.
     *
     * @return PDO
     */
    public function getConnection(): PDO
    {
        return $this->connection;
    }


    /**
     * Prevent cloning (part of the Singleton pattern)
     */
    private function __clone() {}


    /**
     * Prevent unserialization (security measure)
     */
    public function __wakeup()
    {
        throw new \Exception("Cannot unserialize a Singleton.");
    }
}