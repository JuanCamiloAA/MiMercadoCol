<?php

use Illuminate\Support\Facades\Schedule;

// La cartera se revisa a primera hora: quien amanezca vencido no puede volver a comprar a credito.
Schedule::command('credit:block-overdue')->dailyAt('06:00');

// Membresias: cobra renovaciones, mueve a gracia o suspende lo vencido y avisa. De madrugada,
// antes de que abran las cajas; sin solaparse, porque dos rondas a la vez cobrarian dos veces.
Schedule::command('membership:process')->dailyAt('03:00')->withoutOverlapping();

// Saldo a favor: lo que vencio ayer deja de estar disponible (el cobro ya no lo toma; esto lo cierra
// en el libro para que el saldo guardado cuadre con lo que el cliente puede gastar).
Schedule::command('store-credit:expire')->dailyAt('02:30')->withoutOverlapping();

// Pagos por pasarela: lo que vencio sin pagarse se cancela y libera lo apartado (inventario y saldo
// a favor de los pedidos en linea). Cada minuto y sin solaparse.
Schedule::command('payments:expire')->everyMinute()->withoutOverlapping();

// Facturacion electronica: el barrido recoge lo que la cola no alcanzo (reintentos vencidos, lo que
// sigue en proceso, lo tomado por un trabajo que murio y los PDF que no llegaron). Las alertas, una
// vez al dia, a quien configura el modulo en cada empresa.
Schedule::command('fiscal:dispatch')->everyMinute()->withoutOverlapping();
Schedule::command('fiscal:alerts')->dailyAt('07:00')->withoutOverlapping();
