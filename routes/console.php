<?php

use Illuminate\Support\Facades\Schedule;

// The overlap lock expires after 5 minutes, so a crashed run can't pause the sweep for the default 24 hours.
Schedule::command('generations:sync')->everyMinute()->withoutOverlapping(5)->onOneServer();
