<?php

use Illuminate\Support\Facades\Schedule;

/*
| The dashboard also runs this when it loads, so promotions still happen on
| days the scheduler is not enabled.
*/
Schedule::command('rbim:promote-transients')->dailyAt('00:05');
