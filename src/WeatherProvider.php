<?php

namespace TekstTV;

/**
 * Source of the forecast that the weather block turns into a slide.
 */
interface WeatherProvider
{
    /**
     * @param string $location Place name as typed in the block (e.g. "Breda").
     * @return array<string, mixed>|null Weather data in the shape shown in EXTENDING.md, or null on failure.
     */
    public function fetch(string $location): ?array;
}
