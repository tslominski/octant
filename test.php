<?php

    use Octant\Octant;
    require_once  './vendor/autoload.php';

    $ws = Octant::open('./src/')->exclude('vendor/**');
    var_dump($ws->find('file[ext=php]/class#Php*/method[params=0].static')->pluck('fqn'));
