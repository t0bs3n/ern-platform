<?php

namespace App\Http\Controllers;

use App\Calendar\EventCalendar;
use App\Conference\SponsorBand;
use App\Models\Conference;
use App\Models\News;
use Illuminate\View\View;

class HomeController extends Controller
{
    public function __invoke(EventCalendar $calendar): View
    {
        $event = Conference::featured();

        return view('home', [
            'news' => News::published()->orderByDesc('published_at')->orderByDesc('id')->limit(3)->get(),
            'event' => $event,
            // The level Main sponsor of that conference (R4-34).
            'mainSponsors' => SponsorBand::mainSponsors($event),
            // The next three events and deadlines of any kind (R1-08).
            'comingUp' => $calendar->upcoming()->take(3)->values(),
        ]);
    }
}
