<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;

/** A query that fails the way it does when MySQL is stopped (the SQL quotes data on purpose). */
function databaseDown(): QueryException
{
    return new QueryException('mysql', "select * from `users` where `email` = 'someone@example.com'", [],
        new PDOException('SQLSTATE[HY000] [2002] No connection could be made because the target machine actively refused it'));
}

beforeEach(function (): void {
    Route::middleware('api')->get('/api/test/database-down', fn (): never => throw databaseDown());
    Route::middleware('api')->get('/api/test/database-error', fn (): never => throw new QueryException('mysql', 'select 1', [], new PDOException('SQLSTATE[42S02]: Base table not found')));
});

it('answers an API request that hits a stopped database with a plain 503', function (): void {
    Exceptions::fake();

    $this->actingAs(User::factory()->create())
        ->getJson('/api/test/database-down')
        ->assertStatus(503)
        ->assertHeader('Retry-After', '60')
        ->assertExactJson(['message' => 'The service is temporarily unavailable. Try again in a minute.']);

    // Only the answer changes: the outage is still logged in full.
    Exceptions::assertReported(QueryException::class);
});

it('never quotes the SQL or its data in that answer', function (): void {
    $response = $this->getJson('/api/test/database-down');

    expect($response->getContent())->not->toContain('someone@example.com')->not->toContain('SQLSTATE');
});

it('leaves other database errors to the usual handling', function (): void {
    $this->getJson('/api/test/database-error')->assertStatus(500);
});
