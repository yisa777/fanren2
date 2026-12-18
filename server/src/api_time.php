<?php
/**
 * 服务端时间接口：所有时间一律用服务端 time()，客户端时间不可信。
 */
declare(strict_types=1);

function api_time(): array
{
    $now = time();
    return [
        'ok'   => true,
        'now'  => $now,
        'date' => date('Y-m-d H:i:s', $now),
    ];
}
