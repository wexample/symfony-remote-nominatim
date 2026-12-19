<?php

namespace Wexample\SymfonyRemoteNominatim\Exception;

use Throwable;
use Wexample\PhpRemote\Exception\RemoteException;
use Wexample\SymfonyRemoteNominatim\Service\NominatimClient;

/**
 * The service could not answer: unreachable, or refusing.
 * An address it cannot place is no failure: the client answers null.
 */
class NominatimException extends RemoteException
{
    public function __construct(
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct(NominatimClient::KEY, $message, $previous);
    }
}
