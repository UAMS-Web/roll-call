<?php

declare(strict_types=1);

it('is skipped on purpose', function (): void {
    expect(true)->toBeTrue();
})->skip('Planted to show that the skipped-test check fails; removed in the next commit.');
