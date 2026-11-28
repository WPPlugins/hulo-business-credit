<?php
/**
 * Business error with a machine code, an HTTP-style status and extra fields,
 * thrown by the services and turned into an admin notice, a checkout notice,
 * a My Account notice or a REST error by whoever called them.
 */

namespace HuloGlobal\WooCommerce\BusinessCredit;

defined('ABSPATH') || exit;

class BcError extends \RuntimeException
{
    public string $errorCode;
    public int $status;
    /** @var array<string, mixed> */
    public array $extra;

    public function __construct(string $code, string $message, int $status = 400, array $extra = [])
    {
        parent::__construct($message);
        $this->errorCode = $code;
        $this->status = $status;
        $this->extra = $extra;
    }

    public function toWpError(): \WP_Error
    {
        return new \WP_Error('hulo_bc_' . $this->errorCode, $this->getMessage(), ['status' => $this->status, 'error' => $this->errorCode] + $this->extra);
    }
}
