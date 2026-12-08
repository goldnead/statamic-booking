<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class CoachingFakesMatchRealSignaturesTest extends TestCase
{
    public function test_coaching_fakes_match_the_sibling_package(): void
    {
        $root = dirname(__DIR__, 2);
        $source = dirname($root).'/statamic-coaching/src';
        if (! is_dir($source)) {
            $this->markTestSkipped('The sibling statamic-coaching/src directory is unavailable.');
        }

        $fake = $this->signatures($root.'/tests/Fakes/coaching.php');
        $real = $this->signatures($source, array_keys($fake));

        foreach ($fake as $class => $signature) {
            if (str_starts_with($class, 'Goldnead\\Coaching\\Contracts\\')) {
                $this->assertSame($real[$class], $signature, $class);

                continue;
            }

            // The model and service doubles expose the methods the integration uses.
            foreach ($signature as $part => $members) {
                foreach ($members as $name => $form) {
                    $this->assertSame($real[$class][$part][$name] ?? null, $form, "$class $part $name");
                }
            }
        }
    }

    private function signatures(string $path, array $classes = []): array
    {
        $process = new Process([PHP_BINARY, __DIR__.'/../Support/coaching-signature-probe.php', $path, ...$classes]);
        $process->mustRun();

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }
}
