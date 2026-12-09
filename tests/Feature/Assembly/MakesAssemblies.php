<?php

namespace Tests\Feature\Assembly;

use App\Models\Assembly;
use Carbon\CarbonImmutable;

/** Invented assemblies for the tests of release 8: a local date and time in a zone, any status. Filled with forceFill, as the app does. */
trait MakesAssemblies
{
    /** @param  array<string, mixed>  $attributes */
    protected function assembly(string $status = Assembly::INVITED, string $local = '2027-03-12 18:00', string $zone = 'Europe/Berlin', array $attributes = []): Assembly
    {
        $assembly = (new Assembly)->forceFill($attributes + [
            'title' => 'Invented General Assembly', 'format' => Assembly::IN_PERSON, 'timezone' => $zone,
            'starts_at' => CarbonImmutable::parse($local, $zone)->utc(), 'place' => 'Invented hall, Example Street 1',
            'agenda' => "Welcome\nReports\nElections", 'status' => $status,
        ]);
        $assembly->save();

        return $assembly;
    }
}
