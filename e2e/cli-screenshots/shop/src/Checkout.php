<?php declare(strict_types = 1);

namespace App;

final class Checkout
{

	public function pay(Cart $cart): string
	{
		return $cart->total();
	}

	public function ship(Cart $cart): void
	{
		$cart->send();
	}

}
