<?php

use App\Support\RequestFields\RequestSplitDetector;

it('finds several requests in one message, follow-up data and resent templates', function () {
    $found = RequestSplitDetector::detect([
        ['id' => 1, 'body' => "*Solicito autorización para crédito nuevo:*\n*Cliente:* Ana Leticia\n*Sucursal:* Atlacomulco\n*Monto solicitado:* 3000\n*Producto:* s12\n\n*Solicito autorización para crédito renovación:*\n*Cliente:* Juan Gómez\n*Sucursal:* Toluca\n*Monto solicitado:* \$5,500\n*Producto:* s16"],
        ['id' => 2, 'body' => "Cliente: María Ruiz\nSucursal: Ixtlahuaca\nProducto: s12"],
        ['id' => 3, 'body' => 'Monto 4000'],
        ['id' => 4, 'body' => "Cliente: Juan Gómez\nSucursal: Toluca\nMonto solicitado: 6000\nProducto: s16"],
        ['id' => 5, 'body' => 'gracias'],
    ]);

    expect($found)->toHaveCount(3)
        ->and($found[0])->toMatchArray(['client' => 'Ana Leticia', 'branch' => 'Atlacomulco', 'type' => 'Nuevo', 'requested' => '3000', 'message_ids' => [1], 'missing' => []])
        ->and($found[1])->toMatchArray(['client' => 'Juan Gómez', 'requested' => '6000', 'message_ids' => [1, 4]])
        ->and($found[1]['notes'])->toHaveCount(1)
        ->and($found[2])->toMatchArray(['client' => 'María Ruiz', 'requested' => '4000', 'message_ids' => [2, 3]])
        ->and($found[2]['notes'])->toHaveCount(1);
});

it('falls back to the conversation data and says what is missing', function () {
    $found = RequestSplitDetector::detect([['id' => 9, 'body' => 'hola']], ['cliente' => 'Pedro', 'monto_solicitado' => '$2,000']);

    expect($found)->toHaveCount(1)
        ->and($found[0])->toMatchArray(['client' => 'Pedro', 'requested' => '2000', 'message_ids' => [], 'missing' => ['branch', 'product']])
        ->and($found[0]['notes'])->not->toBeEmpty();

    expect(RequestSplitDetector::detect([['id' => 9, 'body' => 'hola']]))->toBe([]);
});
