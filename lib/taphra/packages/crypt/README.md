# taphra/crypt

Authenticated encryption for PHP using [libsodium](https://doc.libsodium.org/) (XSalsa20-Poly1305). Zero framework dependencies — requires only the `ext-sodium` extension, which ships with PHP 7.2+.

---

## Requirements

- PHP 8.2+
- `ext-sodium` (bundled with PHP since 7.2)

---

## Installation

```bash
composer require taphra/crypt
```

---

## API

### `Crypt::encrypt(string $plaintext, string $key): string`

Encrypts a string. A random 24-byte nonce is generated per call, so the same plaintext always produces a different ciphertext. Returns a base64-encoded string (nonce + ciphertext).

```php
use Taphra\Crypt;

$token = Crypt::encrypt('sensitive data', $_ENV['APP_KEY']);
// → "6eMFp3k8zR..." (base64, unique per call)
```

### `Crypt::decrypt(string $ciphertext, string $key): string|false`

Decrypts a string produced by `encrypt()`. Returns the plaintext on success, or `false` if the key is wrong, the ciphertext is truncated, or the authentication tag has been tampered with.

```php
$plain = Crypt::decrypt($token, $_ENV['APP_KEY']);
if ($plain === false) {
    // wrong key or tampered data
}
```

---

## Security properties

| Property | Detail |
|---|---|
| Algorithm | XSalsa20-Poly1305 (`sodium_crypto_secretbox`) |
| Key derivation | BLAKE2b via `sodium_crypto_generichash` — key can be any length |
| Nonce | 24 bytes, randomly generated per call via `random_bytes()` |
| Authentication | Poly1305 MAC — tampering returns `false`, never garbled plaintext |
| Key zeroing | `sodium_memzero()` wipes the derived key bytes from memory after use |

---

## Notes

- Ciphertexts are **not compatible** with the old mcrypt/ECB implementation. Re-encrypt stored data after migrating.
- The key argument is a passphrase of any length — it is stretched to 32 bytes internally. For best security use a high-entropy secret (e.g. 32+ random bytes stored as a hex or base64 string in your environment).
- This class intentionally has no constructors, no state, and no dependencies. It is safe to call from any context.

---

## Package layout

```
packages/crypt/
  composer.json
  src/
    Crypt.php    # Taphra\Crypt — two static methods, no dependencies
```
