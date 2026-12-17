<?php
declare(strict_types=1);

/**
 * Простий кеш із часом життя (крок 6).
 * Якщо є розширення APCu — кеш у пам'яті сервера, інакше — JSON-файли
 * в sys_get_temp_dir(). Обидва варіанти мають TTL і явну інвалідацію.
 */

function cacheUsesApcu(): bool
{
    return function_exists('apcu_fetch') && apcu_enabled();
}

function cacheFile(string $key): string
{
    return sys_get_temp_dir() . '/plants_cache_' . md5($key) . '.json';
}

/**
 * Повертає значення з кешу або обчислює його через $compute і зберігає на $ttlSeconds.
 * $hit після виклику показує, чи було влучання в кеш.
 */
function cacheRemember(string $key, int $ttlSeconds, callable $compute, ?bool &$hit = null): mixed
{
    if (cacheUsesApcu()) {
        $value = apcu_fetch($key, $hit);
        if ($hit) {
            return $value;
        }
        $value = $compute();
        apcu_store($key, $value, $ttlSeconds);
        return $value;
    }

    $file = cacheFile($key);
    if (is_file($file) && (time() - filemtime($file)) < $ttlSeconds) {
        $raw = @file_get_contents($file);
        $value = $raw === false ? null : json_decode($raw, true);
        if (is_array($value)) {
            $hit = true;
            return $value['v'];
        }
    }

    $hit = false;
    $value = $compute();
    // Пишемо у тимчасовий файл і атомарно перейменовуємо, щоб паралельні
    // запити під навантаженням ніколи не прочитали напівзаписаний JSON.
    $tmp = $file . '.' . getmypid() . '.' . mt_rand() . '.tmp';
    if (file_put_contents($tmp, json_encode(['v' => $value], JSON_UNESCAPED_UNICODE)) !== false) {
        @rename($tmp, $file) || @unlink($tmp);
    }
    return $value;
}

/** Явна інвалідація — викликається після зміни даних. */
function cacheForget(string $key): void
{
    if (cacheUsesApcu()) {
        apcu_delete($key);
        return;
    }
    $file = cacheFile($key);
    if (is_file($file)) {
        @unlink($file);
    }
}
