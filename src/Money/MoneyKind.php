<?php

declare(strict_types=1);

namespace KeapExit\Money;

enum MoneyKind: string
{
    case Decimal = 'decimal';
    case MinorUnits = 'minor_units';
    case CurrencyValue = 'currency_value';
    case DecimalString = 'decimal_string';
}
