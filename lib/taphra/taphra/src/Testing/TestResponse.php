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

    /**
     * Wrap a response. The body is read once here, so assertions can read it again.
     */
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

    /**
     * The response body as a string.
     */
    public function getBody(): string
    {
        return $this->body;
    }

    /**
     * All values of a header joined with commas, or '' when the response has no such header.
     */
    public function getHeader(string $name): string
    {
        return $this->response->getHeaderLine($name);
    }

    /**
     * The wrapped PSR-7 response, for checks the helpers here do not cover.
     */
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

    /**
     * Assert the status is 200 OK.
     */
    public function assertOk(): static
    {
        return $this->assertStatus(200);
    }

    /**
     * Assert the status is 201 Created.
     */
    public function assertCreated(): static
    {
        return $this->assertStatus(201);
    }

    /**
     * Assert the status is 204 No Content.
     */
    public function assertNoContent(): static
    {
        return $this->assertStatus(204);
    }

    /**
     * Assert the status is 404 Not Found.
     */
    public function assertNotFound(): static
    {
        return $this->assertStatus(404);
    }

    /**
     * Assert the status is 401 Unauthorized.
     */
    public function assertUnauthorized(): static
    {
        return $this->assertStatus(401);
    }

    /**
     * Assert the status is 403 Forbidden.
     */
    public function assertForbidden(): static
    {
        return $this->assertStatus(403);
    }

    /**
     * Assert the status is 422 Unprocessable Entity (failed validation).
     */
    public function assertUnprocessable(): static
    {
        return $this->assertStatus(422);
    }

    /**
     * Assert the status is a server error (500 to 599).
     */
    public function assertServerError(): static
    {
        Assert::assertGreaterThanOrEqual(500, $this->getStatus(), 'Expected a 5xx status code');
        Assert::assertLessThan(600, $this->getStatus());
        return $this;
    }

    /**
     * Assert the status is a success (200 to 299).
     */
    public function assertSuccessful(): static
    {
        Assert::assertGreaterThanOrEqual(200, $this->getStatus(), 'Expected a 2xx status code');
        Assert::assertLessThan(300, $this->getStatus());
        return $this;
    }

    /**
     * Assert the status is a redirect (300 to 399) and, when $location is given,
     * that the Location header equals it exactly.
     */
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

    /**
     * Assert the body does not contain $text (case-sensitive).
     */
    public function assertDontSee(string $text): static
    {
        Assert::assertStringNotContainsString($text, $this->body);
        return $this;
    }

    /**
     * Assert the body is exactly $expected.
     */
    public function assertBodyEquals(string $expected): static
    {
        Assert::assertSame($expected, $this->body);
        return $this;
    }

    /**
     * Assert the body is empty. A body of "0" also passes (PHPUnit's assertEmpty).
     */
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

    /**
     * Assert the response does not have the header $name.
     */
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

    /**
     * Assert the body is JSON with a top-level key $key. Dot notation is not
     * supported here; use assertJsonPath() for nested keys.
     */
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
