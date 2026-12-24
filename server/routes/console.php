<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('pos:webhook')->everyMinute()->withoutOverlapping(5);
Schedule::command('pos:cek-bayar')->everyFiveMinutes()->withoutOverlapping(5);
Schedule::command('pos:laporan')->hourly();
Schedule::command('pos:bersih-demo')->hourly();
