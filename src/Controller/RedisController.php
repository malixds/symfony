<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\PostRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Демонстрация работы с Redis в Symfony.
 *
 * Контроллер — класс с методами (actions), каждый из которых обрабатывает один URL.
 * Маршруты задаются атрибутами #[Route(...)] над методами (Symfony 6+).
 * Зависимости (\Redis, CacheInterface и т.д.) подставляются автоматически (autowiring).
 */
#[Route('/redis')]
final class RedisController extends AbstractController
{
    private const KEY_COUNTER = 'redis_demo:counter';
    private const KEY_LIST = 'redis_demo:list';
    private const KEY_HASH = 'redis_demo:user';
    private const LIST_MAX = 10;

    /**
     * Главная страница раздела Redis: проверка подключения и ссылки на демо.
     */
    #[Route(name: 'app_redis_index', methods: ['GET'])]
    public function index(\Redis $redis): Response
    {
        $ping = $redis->ping();
        $info = $redis->info(); // массив с версией, памятью, количеством ключей и т.д.

        return $this->render('redis/index.html.twig', [
            'ping' => $ping,
            'info' => $info,
        ]);
    }

    /**
     * Демо "ключ — значение" (SET/GET) и TTL (время жизни ключа).
     * Redis хранит строки; можно задать срок жизни в секундах (SETEX или SET с EX).
     */
    #[Route('/key-value', name: 'app_redis_key_value', methods: ['GET', 'POST'])]
    public function keyValue(Request $request, \Redis $redis): Response
    {
        $value = null;
        $ttl = null;
        $message = '';

        if ($request->isMethod('POST') && $this->isCsrfTokenValid('redis_key_value', $request->request->getString('_csrf_token', ''))) {
            $key = $request->request->getString('key');
            $val = $request->request->getString('value');
            $ttlSeconds = $request->request->getInt('ttl');

            if ($key !== '') {
                if ($ttlSeconds > 0) {
                    $redis->setex($key, $ttlSeconds, $val);
                    $message = "Ключ «{$key}» записан с TTL {$ttlSeconds} сек.";
                } else {
                    $redis->set($key, $val);
                    $message = "Ключ «{$key}» записан (без TTL).";
                }
            }

            $getKey = $request->request->getString('get_key');
            if ($getKey !== '') {
                $value = $redis->get($getKey);
                $ttl = $redis->ttl($getKey);
            }
        }

        return $this->render('redis/key_value.html.twig', [
            'value' => $value,
            'ttl' => $ttl,
            'message' => $message,
        ]);
    }

    /**
     * Счётчик: INCR / DECR. Ключ хранит целое число; операции атомарные.
     */
    #[Route('/counter', name: 'app_redis_counter', methods: ['GET', 'POST'])]
    public function counter(Request $request, \Redis $redis): Response
    {
        if ($request->isMethod('POST') && $this->isCsrfTokenValid('redis_counter', $request->request->getString('_csrf_token', ''))) {
            $action = $request->request->getString('action');
            if ($action === 'incr') {
                $redis->incr(self::KEY_COUNTER);
            } elseif ($action === 'decr') {
                $redis->decr(self::KEY_COUNTER);
            } elseif ($action === 'reset') {
                $redis->set(self::KEY_COUNTER, 0);
            }
        }

        $count = $redis->get(self::KEY_COUNTER) ?: 0;

        return $this->render('redis/counter.html.twig', [
            'count' => (int) $count,
        ]);
    }

    /**
     * Список (list): LPUSH добавляет в начало, LRANGE читает диапазон.
     * Удобно для "последние N действий" или очереди.
     */
    #[Route('/list', name: 'app_redis_list', methods: ['GET', 'POST'])]
    public function list(Request $request, \Redis $redis): Response
    {
        if ($request->isMethod('POST') && $this->isCsrfTokenValid('redis_list', $request->request->getString('_csrf_token', ''))) {
            $item = $request->request->getString('item');
            if ($item !== '') {
                $redis->lPush(self::KEY_LIST, $item);
                $redis->lTrim(self::KEY_LIST, 0, self::LIST_MAX - 1);
            }
        }

        $items = $redis->lRange(self::KEY_LIST, 0, -1) ?: [];

        return $this->render('redis/list.html.twig', [
            'items' => $items,
        ]);
    }

    /**
     * Хеш (hash): один ключ — несколько полей (field => value). Как "объект" или строка в БД.
     */
    #[Route('/hash', name: 'app_redis_hash', methods: ['GET', 'POST'])]
    public function hash(Request $request, \Redis $redis): Response
    {
        $message = '';
        if ($request->isMethod('POST') && $this->isCsrfTokenValid('redis_hash', $request->request->getString('_csrf_token', ''))) {
            $field = $request->request->getString('field');
            $value = $request->request->getString('value');
            if ($field !== '') {
                $redis->hSet(self::KEY_HASH, $field, $value);
                $message = "Поле «{$field}» записано.";
            }
        }

        $data = $redis->hGetAll(self::KEY_HASH) ?: [];

        return $this->render('redis/hash.html.twig', [
            'data' => $data,
            'message' => $message,
        ]);
    }

    /**
     * Cache-aside: сначала смотрим кэш (Symfony Cache с Redis), при промахе — БД, затем пишем в кэш.
     * Показываем, откуда пришли данные (cache или DB).
     */
    #[Route('/cache-demo/{id}', name: 'app_redis_cache_demo', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function cacheDemo(int $id, PostRepository $postRepository, #[Autowire(service: 'cache.app')] CacheItemPoolInterface $cachePool): Response
    {
        $cacheKey = 'post_' . $id;
        $cacheItem = $cachePool->getItem($cacheKey);

        if (!$cacheItem->isHit()) {
            $post = $postRepository->find($id);
            if ($post === null) {
                throw $this->createNotFoundException('Пост не найден.');
            }
            $data = [
                'id' => $post->getId(),
                'title' => $post->getTitle(),
                'body' => $post->getContent(),
            ];
            $cacheItem->set($data);
            $cacheItem->expiresAfter(60);
            $cachePool->save($cacheItem);
            $fromCache = false;
        } else {
            $data = $cacheItem->get();
            $fromCache = true;
        }

        return $this->render('redis/cache_demo.html.twig', [
            'post' => $data,
            'cacheKey' => $cacheKey,
            'fromCache' => $fromCache,
        ]);
    }
}
