<?php

namespace Laragento\Connection;

use Closure;
use Illuminate\Database\QueryException;
use Magento\Framework\DB\Adapter\AdapterInterface;

/**
 * Laravel's connection on the open connection of Magento.
 *
 * Magento counts its open transactions itself, and Laravel must use the same counter: otherwise a transaction of
 * Laravel inside one of Magento would save half of the work.
 */
trait OfMagento
{
    private AdapterInterface $magento;

    public function setMagentoConnection(AdapterInterface $magento): static
    {
        $this->magento = $magento;

        return $this;
    }

    /** Asked every time, because Magento can close its connection and open another one */
    public function getPdo()
    {
        return $this->magento->getConnection();
    }

    public function getReadPdo()
    {
        return $this->getPdo();
    }

    public function reconnect()
    {
        $this->magento->closeConnection();
    }

    public function beginTransaction()
    {
        $this->magento->beginTransaction();
        $this->transactions = $this->magento->getTransactionLevel();
    }

    public function commit()
    {
        $this->magento->commit();
        $this->transactions = $this->magento->getTransactionLevel();
    }

    public function rollBack($toLevel = null)
    {
        $toLevel ??= $this->magento->getTransactionLevel() - 1;
        while ($this->magento->getTransactionLevel() > max(0, $toLevel)) {
            $this->magento->rollBack();
        }
        $this->transactions = $this->magento->getTransactionLevel();
    }

    public function transactionLevel()
    {
        return $this->magento->getTransactionLevel();
    }

    public function transaction(Closure $callback, $attempts = 1)
    {
        for ($attempt = 1; ; $attempt++) {
            $this->beginTransaction();
            try {
                $result = $callback($this);
                $this->commit();

                return $result;
            } catch (\Throwable $e) {
                if ($this->transactionLevel() > 0) {
                    $this->rollBack();
                }
                // inside another transaction there is nothing to repeat, all of it is lost
                if ($attempt >= $attempts || $this->transactionLevel() > 0 || ! $this->causedByConcurrencyError($e)) {
                    throw $e;
                }
            }
        }
    }

    /** A query is repeated on a new connection only outside a transaction, also one that Magento started */
    protected function handleQueryException(QueryException $e, $query, $bindings, Closure $callback)
    {
        $this->transactions = $this->magento->getTransactionLevel();

        return parent::handleQueryException($e, $query, $bindings, $callback);
    }
}
