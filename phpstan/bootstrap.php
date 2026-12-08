<?php

// Larastan's package application does not boot the addon's view namespace.
app('view')->addNamespace('statamic-booking', __DIR__.'/../resources/views');
