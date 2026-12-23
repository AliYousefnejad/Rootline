<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('sweep')->everyMinute()->withoutOverlapping(10);
Schedule::command('fixes:follow')->everyFiveMinutes()->withoutOverlapping(30);
