<?php

namespace App\Support\Locks;

use Illuminate\Database\Eloquent\Model;

/**
 * Reads a row again with FOR UPDATE, inside the caller's transaction.
 *
 * A status button can reach the server twice (two clicks, two tabs, a page left open). The model
 * the route gave us, and the relations a form request loaded on it, were read before the lock and
 * may be old. The caller works only with the model this returns, and calls it as the first query
 * of the transaction, so the second request waits here and then sees what the first one wrote.
 */
class LockedRow
{
    /**
     * @template T of Model
     *
     * @param  T  $model
     * @return T
     */
    public static function reread(Model $model): Model
    {
        return $model->newQuery()->whereKey($model->getKey())->lockForUpdate()->firstOrFail();
    }
}
