<?php declare(strict_types = 1);

namespace Bug767;

class Currency {
  const GBP = 'GBP';
  const USD = 'USD';
  const EUR = 'EUR';
}

class A {
  const SUPPORTED_CURRENCIES = [
    Currency::GBP,
    Currency::USD,
  ];
}

foreach (A::SUPPORTED_CURRENCIES as $currency) {
  switch ($currency) {
    case Currency::GBP:
      echo "good money";
      break;
    case Currency::USD:
      echo "bad money";
      break;
    case Currency::EUR:
      echo "impossible";
  }
}

switch ('something') {
	case 'else':
		return 1;
}
