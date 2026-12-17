<?php
declare(strict_types=1);

/**
 * Профілювання (крок 1) і лічильник SQL-запитів (крок 3).
 *
 *  - Profiler::start() / Profiler::finish() — microtime(true) і
 *    memory_get_peak_usage(true) навколо обробки запиту; результат іде
 *    в заголовки відповіді X-Exec-Time-Ms, X-Peak-Memory-MB, X-Query-Count
 *    і в error_log (видно в логах Apache / `docker compose logs web`).
 *  - CountingPDO — обгортка над PDO: рахує кожен query()/exec() і кожен
 *    execute() підготовленого запиту (через власний клас PDOStatement).
 */

final class QueryCounter
{
    public static int $count = 0;
}

/** Кожен execute() підготовленого запиту — це один SQL-запит до сервера. */
class CountingStatement extends PDOStatement
{
    protected function __construct()
    {
    }

    public function execute(?array $params = null): bool
    {
        QueryCounter::$count++;
        return parent::execute($params);
    }
}

class CountingPDO extends PDO
{
    public function __construct(string $dsn, ?string $username = null, ?string $password = null, ?array $options = null)
    {
        parent::__construct($dsn, $username, $password, $options);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [CountingStatement::class]);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        QueryCounter::$count++;
        return $fetchMode === null
            ? parent::query($query)
            : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        QueryCounter::$count++;
        return parent::exec($statement);
    }
}

final class Profiler
{
    private static ?float $start = null;

    public static function start(): void
    {
        self::$start = microtime(true);
        QueryCounter::$count = 0;
    }

    /** Знімає показники, додає заголовки й пише рядок у error_log. Викликати до виводу тіла. */
    public static function finish(string $label): void
    {
        if (self::$start === null) {
            return;
        }
        $elapsedMs = (microtime(true) - self::$start) * 1000;
        $peakMb = memory_get_peak_usage(true) / 1024 / 1024;     // виділено процесу (блоками по 2 МБ)
        $usedMb = memory_get_peak_usage(false) / 1024 / 1024;    // фактично використано скриптом
        $queries = QueryCounter::$count;

        if (!headers_sent()) {
            header(sprintf('X-Exec-Time-Ms: %.2f', $elapsedMs));
            header(sprintf('X-Peak-Memory-MB: %.2f', $peakMb));
            header(sprintf('X-Peak-Memory-Used-MB: %.2f', $usedMb));
            header('X-Query-Count: ' . $queries);
        }
        error_log(sprintf('[profile] %s: час %.2f мс, пам\'ять %.2f МБ (used %.2f МБ), SQL-запитів: %d',
            $label, $elapsedMs, $peakMb, $usedMb, $queries));
        self::$start = null;
    }
}
