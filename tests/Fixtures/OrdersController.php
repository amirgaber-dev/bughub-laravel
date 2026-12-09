<?php

namespace AmirGaberDev\BugHub\Tests\Fixtures;

use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Blade;

/** A page of a host dashboard that renders the widget (WidgetTest). */
class OrdersController extends Controller
{
    public function index()
    {
        return Blade::render('<x-bughub::widget />');
    }
}
