<?php declare(strict_types = 1);

use function PHPStan\dumpType;
use function PHPStan\Testing\assertType;

class CallbackField {}

class Model
{
    /**
     * @param array{expr: \Closure<T of self>(T): mixed, ...<mixed>} $seed
     *
     * @return CallbackField
     */
    public function addCalculatedField(string $name, $seed)
    {
        return new CallbackField();
    }
}

class Invoice extends Model
{
    protected function init(): void
    {
        $this->addCalculatedField('xx', ['expr' => static function (self $m) {
            return 10.0;
        }, 'type' => 'float']);
    }
}
