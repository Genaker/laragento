<?php

namespace Laragento\Payments;

/** The provider did not answer, or its message is not signed. Nothing is known about the money: the order waits, and is asked about again */
class GatewayException extends \RuntimeException {}
