<?php

class Enum
{
    const FIRST = 1;
}

function enum(): Enum
{
    return new Enum();
}
