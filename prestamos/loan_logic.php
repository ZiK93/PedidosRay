<?php
declare(strict_types=1);

function prestamos_money_to_cents(string $amount): int
{
    if (!preg_match('/\A([0-9]*)(?:\.([0-9]{1,2}))?\z/', $amount, $matches)
        || ($matches[1] === '' && !isset($matches[2]))) {
        throw new InvalidArgumentException('Invalid monetary amount.');
    }

    $whole = ltrim($matches[1], '0');
    $whole = $whole === '' ? '0' : $whole;
    $maximumWhole = (string) intdiv(PHP_INT_MAX, 100);
    if (
        strlen($whole) > strlen($maximumWhole)
        || (strlen($whole) === strlen($maximumWhole) && strcmp($whole, $maximumWhole) > 0)
    ) {
        throw new OverflowException('The monetary amount is too large.');
    }

    $fraction = str_pad($matches[2] ?? '', 2, '0');
    $wholeCents = (int) $whole * 100;
    $fractionCents = (int) $fraction;
    if ($wholeCents > PHP_INT_MAX - $fractionCents) {
        throw new OverflowException('The monetary amount is too large.');
    }

    return $wholeCents + $fractionCents;
}

function prestamos_cents_to_money(int $cents): string
{
    if ($cents < 0) {
        throw new InvalidArgumentException('A monetary amount cannot be negative.');
    }

    return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
}

function prestamos_fixed_payment_60_months(int $principalCents): int
{
    if ($principalCents <= 0) {
        throw new InvalidArgumentException('Invalid loan principal.');
    }

    if ($principalCents > intdiv(PHP_INT_MAX - 5000, 200)) {
        throw new OverflowException('The interest calculation exceeds the supported range.');
    }
    $initialInterest = intdiv($principalCents * 200 + 5000, 10000);
    $payment = max($initialInterest + 1, (int) round($principalCents * 0.02 / (1 - pow(1.02, -60))));
    do {
        $balance = $principalCents;
        for ($month = 0; $month < 60 && $balance > 0; $month++) {
            $balance = prestamos_calculate_installment($balance, $payment, 200, false)['balance_cents'];
        }
        if ($balance > 0) {
            $payment++;
        }
    } while ($balance > 0);

    return $payment;
}

function prestamos_calculate_free_payment(int $balanceCents, int $paymentCents): array
{
    if ($balanceCents <= 0 || $paymentCents <= 0 || $paymentCents > $balanceCents) {
        throw new InvalidArgumentException('El abono debe ser mayor que cero y no superar el saldo pendiente.');
    }

    return [
        'payment_cents' => $paymentCents,
        'interest_cents' => 0,
        'principal_cents' => $paymentCents,
        'balance_cents' => $balanceCents - $paymentCents,
    ];
}

function prestamos_balance_with_adjustments(int $balanceCents, int $lastPaymentNumber, array $adjustments): int
{
    foreach ($adjustments as $adjustment) {
        if ((int) $adjustment['aplicado_despues_cuota'] >= $lastPaymentNumber) {
            $amountCents = prestamos_money_to_cents((string) $adjustment['monto']);
            if ($amountCents > PHP_INT_MAX - $balanceCents) {
                throw new OverflowException('The adjusted loan balance exceeds the supported range.');
            }
            $balanceCents += $amountCents;
        }
    }

    return $balanceCents;
}

function prestamos_calculate_installment(
    int $balanceCents,
    int $monthlyPaymentCents,
    int $monthlyRateBasisPoints,
    bool $interestWaived
): array {
    if ($balanceCents <= 0 || $monthlyPaymentCents <= 0 || $monthlyRateBasisPoints < 0) {
        throw new InvalidArgumentException('Invalid loan values.');
    }

    if ($interestWaived || $monthlyRateBasisPoints === 0) {
        $interestCents = 0;
    } else {
        if ($balanceCents > intdiv(PHP_INT_MAX - 5000, $monthlyRateBasisPoints)) {
            throw new OverflowException('The interest calculation exceeds the supported range.');
        }
        $interestCents = intdiv(
            ($balanceCents * $monthlyRateBasisPoints) + 5000,
            10000
        );
    }

    if ($interestCents >= $monthlyPaymentCents && $balanceCents > 0) {
        throw new DomainException('The monthly installment must exceed the interest due.');
    }

    $paymentCents = min($monthlyPaymentCents, $balanceCents + $interestCents);
    $principalCents = $paymentCents - $interestCents;
    $remainingBalanceCents = $balanceCents - $principalCents;

    return [
        'payment_cents' => $paymentCents,
        'interest_cents' => $interestCents,
        'principal_cents' => $principalCents,
        'balance_cents' => $remainingBalanceCents,
    ];
}

function prestamos_due_installments(
    DateTimeImmutable $firstDueDate,
    DateTimeImmutable $today,
    array $paymentsByInstallment
): array {
    $installments = [];
    $installmentNumber = 1;
    $dueDate = $firstDueDate;
    $anchorDay = (int) $firstDueDate->format('j');

    while ($dueDate <= $today) {
        $installments[] = [
            'number' => $installmentNumber,
            'due_date' => $dueDate->format('Y-m-d'),
            'paid' => isset($paymentsByInstallment[$installmentNumber]),
        ];

        $nextMonth = $dueDate->modify('first day of next month');
        $dueDate = $nextMonth->setDate(
            (int) $nextMonth->format('Y'),
            (int) $nextMonth->format('n'),
            min($anchorDay, (int) $nextMonth->format('t'))
        );
        $installmentNumber++;
    }

    return $installments;
}
