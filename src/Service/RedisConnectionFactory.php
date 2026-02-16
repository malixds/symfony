<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Создаёт подключение к Redis из DSN (например redis://redis:6379).
 *
 * Зачем фабрика: в Symfony все зависимости получаются через "контейнер сервисов" (Service Container).
 * Класс \Redis нельзя просто объявить сервисом — нужно вызвать connect() с параметрами из .env.
 * Фабрика (factory) — это способ сказать контейнеру: "создай объект через метод этого класса".
 */
final class RedisConnectionFactory
{
    public static function create(string $dsn): \Redis
    {
        $params = parse_url($dsn);
        if ($params === false || !isset($params['host'])) {
            throw new \InvalidArgumentException('Invalid REDIS_DSN: ' . $dsn);
        }

        $host = $params['host'];
        $port = isset($params['port']) ? (int) $params['port'] : 6379;
        $redis = new \Redis();
        $redis->connect($host, $port);

        if (isset($params['pass']) && $params['pass'] !== '') {
            $redis->auth($params['pass']);
        }

        // Опционально: выбрать базу (0–15). В DSN может быть path: redis://host/1
        if (isset($params['path']) && $params['path'] !== '' && $params['path'] !== '/') {
            $db = (int) ltrim($params['path'], '/');
            $redis->select($db);
        }

        return $redis;
    }
}
