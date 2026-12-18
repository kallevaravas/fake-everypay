<?php

declare(strict_types=1);

namespace FakeEveryPay;

/**
 * The fake's SQLite database: the payments, the nonces already used, refunds and other transactions, and the callbacks
 * with their delivery attempts. The web server and the worker share the file (WAL mode, a busy timeout). Times are
 * stored as Time::iso() text, so they compare as text.
 */
final class Store
{
    private const SCHEMA = <<<'SQL'
        CREATE TABLE IF NOT EXISTS payments (
          payment_reference TEXT PRIMARY KEY,
          link_id TEXT NOT NULL UNIQUE,
          api_username TEXT NOT NULL,
          account_name TEXT NOT NULL,
          currency TEXT NOT NULL,
          order_reference TEXT NOT NULL,
          amount INTEGER NOT NULL,
          standing_amount INTEGER NOT NULL,
          state TEXT NOT NULL,
          method_source TEXT,
          email TEXT,
          customer_ip TEXT,
          customer_url TEXT NOT NULL,
          locale TEXT,
          preferred_country TEXT,
          mobile_access_token TEXT,
          base_url TEXT NOT NULL,
          error_code INTEGER,
          error_message TEXT,
          next_state TEXT,
          next_at TEXT,
          details TEXT,
          request TEXT NOT NULL,
          created_at TEXT NOT NULL,
          updated_at TEXT NOT NULL,
          transaction_time TEXT
        );
        CREATE INDEX IF NOT EXISTS payments_order_reference ON payments (api_username, order_reference);
        CREATE INDEX IF NOT EXISTS payments_next_at ON payments (next_at);
        CREATE TABLE IF NOT EXISTS nonces (
          nonce TEXT PRIMARY KEY,
          created_at TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS transactions (
          id INTEGER PRIMARY KEY AUTOINCREMENT,
          payment_reference TEXT NOT NULL,
          type TEXT NOT NULL,
          amount INTEGER,
          transaction_reference TEXT NOT NULL,
          created_at TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS callbacks (
          id INTEGER PRIMARY KEY AUTOINCREMENT,
          payment_reference TEXT NOT NULL,
          order_reference TEXT NOT NULL,
          event_name TEXT NOT NULL,
          url TEXT NOT NULL,
          status TEXT NOT NULL,
          attempts INTEGER NOT NULL DEFAULT 0,
          next_attempt_at TEXT,
          last_status INTEGER,
          last_error TEXT,
          created_at TEXT NOT NULL,
          sent_at TEXT
        );
        CREATE INDEX IF NOT EXISTS callbacks_due ON callbacks (status, next_attempt_at);
        SQL;

    /** The payment columns updatePayment() may change */
    private const PAYMENT_COLUMNS = [
        'state', 'method_source', 'standing_amount', 'error_code', 'error_message', 'next_state', 'next_at', 'details',
        'updated_at', 'transaction_time',
    ];

    /** The callback columns updateCallback() may change */
    private const CALLBACK_COLUMNS = ['status', 'attempts', 'next_attempt_at', 'last_status', 'last_error', 'sent_at'];

    /**
     * @param \PDO $db from connect()
     */
    public function __construct(private readonly \PDO $db)
    {
    }

    /**
     * Opens the database file, creating it and its tables when missing. ':memory:' gives a database that lives as
     * long as the connection (the tests).
     *
     * @param string $path
     * @return \PDO
     */
    public static function connect(string $path): \PDO
    {
        if ($path !== ':memory:' && !is_dir(dirname($path)) && !mkdir(dirname($path), 0775, true) && !is_dir(dirname($path))) {
            throw new \RuntimeException('Store::connect: cannot create the folder of ' . $path);
        }
        $db = new \PDO('sqlite:' . $path, null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ]);
        $db->exec('PRAGMA busy_timeout = 5000');
        if ($path !== ':memory:') {
            $db->exec('PRAGMA journal_mode = WAL');
        }
        $db->exec(self::SCHEMA);

        return $db;
    }

    /**
     * Stores a new payment.
     *
     * @param array<string, mixed> $row every column
     * @return void
     */
    public function insertPayment(array $row): void
    {
        $columns = array_keys($row);
        $this->db->prepare('INSERT INTO payments (' . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')')->execute($row);
    }

    /**
     * A payment by its reference.
     *
     * @param string $reference
     * @return array<string, mixed>|null
     */
    public function payment(string $reference): ?array
    {
        return $this->one('SELECT * FROM payments WHERE payment_reference = :reference', ['reference' => $reference]);
    }

    /**
     * A payment by the id in its payment page's address.
     *
     * @param string $linkId
     * @return array<string, mixed>|null
     */
    public function paymentByLink(string $linkId): ?array
    {
        return $this->one('SELECT * FROM payments WHERE link_id = :link', ['link' => $linkId]);
    }

    /**
     * The newest payments first, optionally only of an order reference or in a state.
     *
     * @param string|null $orderReference
     * @param string|null $state
     * @param int $limit
     * @return list<array<string, mixed>>
     */
    public function payments(?string $orderReference, ?string $state, int $limit): array
    {
        $where = [];
        $params = [];
        if ($orderReference !== null) {
            $where[] = 'order_reference = :order_reference';
            $params['order_reference'] = $orderReference;
        }
        if ($state !== null) {
            $where[] = 'state = :state';
            $params['state'] = $state;
        }

        return $this->all('SELECT * FROM payments' . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY created_at DESC, rowid DESC LIMIT ' . max(1, $limit), $params);
    }

    /**
     * Whether the merchant has a payment with this order reference, in one of the states (any state when null).
     *
     * @param string $apiUsername
     * @param string $orderReference
     * @param list<string>|null $states
     * @return bool
     */
    public function orderReferenceUsed(string $apiUsername, string $orderReference, ?array $states): bool
    {
        $params = ['user' => $apiUsername, 'order_reference' => $orderReference];
        $sql = 'SELECT 1 FROM payments WHERE api_username = :user AND order_reference = :order_reference';
        if ($states !== null) {
            $sql .= ' AND state IN (' . $this->placeholders('state', $states, $params) . ')';
        }

        return $this->one($sql . ' LIMIT 1', $params) !== null;
    }

    /**
     * Changes a payment, only while its state is one of $states (any state when null), so two requests cannot both
     * finish the same payment.
     *
     * @param string $reference
     * @param array<string, mixed> $changes column => value
     * @param list<string>|null $states
     * @return bool whether the payment was changed
     */
    public function updatePayment(string $reference, array $changes, ?array $states = null): bool
    {
        $params = ['reference' => $reference];
        $set = [];
        foreach ($changes as $column => $value) {
            if (!in_array($column, self::PAYMENT_COLUMNS, true)) {
                throw new \InvalidArgumentException("Store::updatePayment: {$column} cannot be changed");
            }
            $set[] = "{$column} = :set_{$column}";
            $params['set_' . $column] = $value;
        }
        $sql = 'UPDATE payments SET ' . implode(', ', $set) . ' WHERE payment_reference = :reference';
        if ($states !== null) {
            $sql .= ' AND state IN (' . $this->placeholders('state', $states, $params) . ')';
        }
        $statement = $this->db->prepare($sql);
        $statement->execute($params);

        return $statement->rowCount() > 0;
    }

    /**
     * The payments in sent_for_processing whose bank answer is due.
     *
     * @param string $now Time::iso()
     * @return list<array<string, mixed>>
     */
    public function duePayments(string $now): array
    {
        return $this->all("SELECT * FROM payments WHERE state = 'sent_for_processing' AND next_at IS NOT NULL AND next_at <= :now ORDER BY next_at", ['now' => $now]);
    }

    /**
     * Records a nonce; false when it was used before. Nonces older than a day are forgotten.
     *
     * @param string $nonce
     * @param string $now Time::iso()
     * @param string $forgetBefore Time::iso()
     * @return bool
     */
    public function useNonce(string $nonce, string $now, string $forgetBefore): bool
    {
        $this->db->prepare('DELETE FROM nonces WHERE created_at < :before')->execute(['before' => $forgetBefore]);
        $statement = $this->db->prepare('INSERT OR IGNORE INTO nonces (nonce, created_at) VALUES (:nonce, :now)');
        $statement->execute(['nonce' => $nonce, 'now' => $now]);

        return $statement->rowCount() === 1;
    }

    /**
     * Records a refund, capture or void of a payment.
     *
     * @param string $reference
     * @param string $type refund, capture or void
     * @param int|null $amount cents
     * @param string $now Time::iso()
     * @return string the transaction's reference
     */
    public function addTransaction(string $reference, string $type, ?int $amount, string $now): string
    {
        $transaction = bin2hex(random_bytes(32));
        $this->db->prepare('INSERT INTO transactions (payment_reference, type, amount, transaction_reference, created_at) VALUES (:reference, :type, :amount, :transaction, :now)')
            ->execute(['reference' => $reference, 'type' => $type, 'amount' => $amount, 'transaction' => $transaction, 'now' => $now]);

        return $transaction;
    }

    /**
     * A payment's refunds, captures and voids, oldest first.
     *
     * @param string $reference
     * @return list<array<string, mixed>>
     */
    public function transactions(string $reference): array
    {
        return $this->all('SELECT type, amount, transaction_reference, created_at FROM transactions WHERE payment_reference = :reference ORDER BY id', ['reference' => $reference]);
    }

    /**
     * Stores a callback to send.
     *
     * @param array<string, mixed> $row
     * @return int its id
     */
    public function insertCallback(array $row): int
    {
        $columns = array_keys($row);
        $this->db->prepare('INSERT INTO callbacks (' . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')')->execute($row);

        return (int)$this->db->lastInsertId();
    }

    /**
     * A callback by its id.
     *
     * @param int $id
     * @return array<string, mixed>|null
     */
    public function callback(int $id): ?array
    {
        return $this->one('SELECT * FROM callbacks WHERE id = :id', ['id' => $id]);
    }

    /**
     * Changes a callback.
     *
     * @param int $id
     * @param array<string, mixed> $changes column => value
     * @return void
     */
    public function updateCallback(int $id, array $changes): void
    {
        $params = ['id' => $id];
        $set = [];
        foreach ($changes as $column => $value) {
            if (!in_array($column, self::CALLBACK_COLUMNS, true)) {
                throw new \InvalidArgumentException("Store::updateCallback: {$column} cannot be changed");
            }
            $set[] = "{$column} = :set_{$column}";
            $params['set_' . $column] = $value;
        }
        $this->db->prepare('UPDATE callbacks SET ' . implode(', ', $set) . ' WHERE id = :id')->execute($params);
    }

    /**
     * Takes a waiting callback for sending; false when another process took it first.
     *
     * @param int $id
     * @return bool
     */
    public function claimCallback(int $id): bool
    {
        $statement = $this->db->prepare("UPDATE callbacks SET status = 'sending' WHERE id = :id AND status = 'pending'");
        $statement->execute(['id' => $id]);

        return $statement->rowCount() === 1;
    }

    /**
     * The newest callbacks first, optionally of one payment.
     *
     * @param string|null $reference
     * @param int $limit
     * @return list<array<string, mixed>>
     */
    public function callbacks(?string $reference, int $limit): array
    {
        return $reference === null
            ? $this->all('SELECT * FROM callbacks ORDER BY id DESC LIMIT ' . max(1, $limit), [])
            : $this->all('SELECT * FROM callbacks WHERE payment_reference = :reference ORDER BY id DESC LIMIT ' . max(1, $limit), ['reference' => $reference]);
    }

    /**
     * The callbacks waiting whose next try is due, oldest first.
     *
     * @param string $now Time::iso()
     * @return list<array<string, mixed>>
     */
    public function dueCallbacks(string $now): array
    {
        return $this->all("SELECT * FROM callbacks WHERE status = 'pending' AND next_attempt_at <= :now ORDER BY id", ['now' => $now]);
    }

    /**
     * Forgets everything: payments, nonces, transactions and callbacks.
     *
     * @return void
     */
    public function reset(): void
    {
        $this->db->exec('DELETE FROM payments; DELETE FROM nonces; DELETE FROM transactions; DELETE FROM callbacks;');
    }

    /**
     * Numbered placeholders for an IN list, added to the parameters.
     *
     * @param string $name
     * @param list<string> $values
     * @param array<string, mixed> $params
     * @return string
     */
    private function placeholders(string $name, array $values, array &$params): string
    {
        $names = [];
        foreach ($values as $i => $value) {
            $names[] = ":{$name}_{$i}";
            $params["{$name}_{$i}"] = $value;
        }

        return $names !== [] ? implode(', ', $names) : 'NULL';
    }

    /**
     * @param string $sql
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private function one(string $sql, array $params): ?array
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        $row = $statement->fetch();

        return is_array($row) ? $row : null;
    }

    /**
     * @param string $sql
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function all(string $sql, array $params): array
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);

        return array_values($statement->fetchAll());
    }
}
