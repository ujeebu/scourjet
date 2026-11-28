<?php

namespace Taphra\Testing;

use PHPUnit\Framework\Assert;
use Psr\Http\Message\ResponseInterface;

/**
 * Wraps a PSR-7 ResponseInterface with chainable PHPUnit assertion helpers.
 *
 * Returned by HttpTestCase::get(), post(), put(), patch(), delete(), and postJson().
 *
 * Usage:
 *   $this->get('/users/1')
 *        ->assertOk()
 *        ->assertSee('Alice')
 *        ->assertHeader('Content-Type', 'text/html');
 *
 *   $this->postJson('/api/users', ['name' => 'Bob'])
 *        ->assertStatus(201)
 *        ->assertJsonPath('name', 'Bob');
 */
class TestResponse
{
    private ResponseInterface $response;
    private string $body;

    public function __construct(ResponseInterface $response)
    {
        $this->response = $response;
        $this->body     = (string) $response->getBody();
    }

    // ── Raw accessors ─────────────────────────────────────────────────────────

    public function getStatus(): int
    {
        return $this->response->getStatusCode();
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getHeader(string $name): string
    {
        return $this->response->getHeaderLine($name);
    }

    public function getPsr7Response(): ResponseInterface
    {
        return $this->response;
    }

    /**
     * Decode the response body as JSON and return the resulting array/value.
     *
     * @param  bool $assoc  When true (default) objects are decoded as arrays.
     * @return mixed
     */
    public function json(bool $assoc = true): mixed
    {
        $decoded = json_decode($this->body, $assoc);
        Assert::assertNotNull(
            $decoded,
            'Response body is not valid JSON: ' . substr($this->body, 0, 200)
        );
        return $decoded;
    }

    // ── Status assertions ─────────────────────────────────────────────────────

    public function assertStatus(int $expected): static
    {
        Assert::assertSame(
            $expected,
            $this->getStatus(),
            "Expected HTTP status {$expected}, got {$this->getStatus()}"
        );
        return $this;
    }

    public function assertOk(): static
    {
        return $this->assertStatus(200);
    }

    public function assertCreated(): static
    {
        return $this->assertStatus(201);
    }

    public function assertNoContent(): static
    {
        return $this->assertStatus(204);
    }

    public function assertNotFound(): static
    {
        return $this->assertStatus(404);
    }

    public function assertUnauthorized(): static
    {
        return $this->assertStatus(401);
    }

    public function assertForbidden(): static
    {
        return $this->assertStatus(403);
    }

    public function assertUnprocessable(): static
    {
        return $this->assertStatus(422);
    }

    public function assertServerError(): static
    {
        Assert::assertGreaterThanOrEqual(500, $this->getStatus(), 'Expected a 5xx status code');
        Assert::assertLessThan(600, $this->getStatus());
        return $this;
    }

    public function assertSuccessful(): static
    {
        Assert::assertGreaterThanOrEqual(200, $this->getStatus(), 'Expected a 2xx status code');
        Assert::assertLessThan(300, $this->getStatus());
        return $this;
    }

    public function assertRedirect(?string $location = null): static
    {
        Assert::assertGreaterThanOrEqual(300, $this->getStatus(), 'Expected a 3xx redirect');
        Assert::assertLessThan(400, $this->getStatus());
        if ($location !== null) {
            Assert::assertSame($location, $this->getHeader('Location'));
        }
        return $this;
    }

    // ── Body assertions ───────────────────────────────────────────────────────

    public function assertSee(string $text): static
    {
        Assert::assertStringContainsString($text, $this->body);
        return $this;
    }

    public function assertDontSee(string $text): static
    {
        Assert::assertStringNotContainsString($text, $this->body);
        return $this;
    }

    public function assertBodyEquals(string $expected): static
    {
        Assert::assertSame($expected, $this->body);
        return $this;
    }

    public function assertBodyEmpty(): static
    {
        Assert::assertEmpty($this->body);
        return $this;
    }

    // ── Header assertions ─────────────────────────────────────────────────────

    /**
     * Assert that the response includes the given header with the given value.
     * Pass null for $value to assert the header exists regardless of value.
     */
    public function assertHeader(string $name, ?string $value = null): static
    {
        Assert::assertTrue(
            $this->response->hasHeader($name),
            "Response does not contain header [{$name}]"
        );
        if ($value !== null) {
            Assert::assertSame($value, $this->getHeader($name));
        }
        return $this;
    }

    public function assertHeaderMissing(string $name): static
    {
        Assert::assertFalse(
            $this->response->hasHeader($name),
            "Response unexpectedly contains header [{$name}]"
        );
        return $this;
    }

    // ── JSON assertions ───────────────────────────────────────────────────────

    /**
     * Assert the response body is valid JSON containing the given key/value pair.
     * Uses dot-notation for nested keys: 'user.email', 'items.0.id'.
     */
    public function assertJsonPath(string $key, mixed $expected): static
    {
        $data  = $this->json();
        $value = $this->dotGet($data, $key);
        Assert::assertEquals(
            $expected,
            $value,
            "JSON path [{$key}] does not match expected value."
        );
        return $this;
    }

    /**
     * Assert the response body is valid JSON that contains all the given key/value pairs.
     * Only checks the given keys; extra keys in the response are allowed.
     */
    public function assertJsonFragment(array $fragment): static
    {
        $data = $this->json();
        foreach ($fragment as $key => $value) {
            Assert::assertArrayHasKey($key, $data, "JSON response is missing key [{$key}]");
            Assert::assertEquals($value, $data[$key]);
        }
        return $this;
    }

    /**
     * Assert the response body is valid JSON that exactly equals the given array.
     */
    public function assertJsonEquals(array $expected): static
    {
        Assert::assertSame($expected, $this->json());
        return $this;
    }

    public function assertJsonHasKey(string $key): static
    {
        $data = $this->json();
        Assert::assertArrayHasKey($key, $data, "JSON response is missing key [{$key}]");
        return $this;
    }

    // ── Internals ─────────────────────────────────────────────────────────────

    /**
     * Read a value from a nested array using dot notation.
     * Handles numeric segments for array indices.
     */
    private function dotGet(mixed $data, string $key): mixed
    {
        $segments = explode('.', $key);
        $current  = $data;
        foreach ($segments as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return null;
            }
            $current = $current[$segment];
        }
        return $current;
    }
}
