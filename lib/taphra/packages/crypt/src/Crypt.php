<?php
namespace Taphra;

/*

Taphra (https://github.com/taphra/taphra)

*/

/**
 * Authenticated encryption (XSalsa20-Poly1305, libsodium secretbox).
 *
 * Two separate entry points:
 *
 *   encrypt() / decrypt()
 *     For a random secret key of at least 32 bytes, such as the 64-character
 *     hex APP_SECRET_KEY that `php taphra key:generate` writes. A shorter or
 *     empty key throws. Each message gets a random salt and nonce; the salt
 *     derives a fresh per-message key from yours with keyed BLAKE2b.
 *
 *   encryptWithPassphrase() / decryptWithPassphrase()
 *     For a secret a person types. The key is derived with Argon2id
 *     (sodium_crypto_pwhash) and a random salt stored with the ciphertext,
 *     which makes guessing slow. Each call costs about 64 MB of memory and
 *     up to about a tenth of a second, so do not use it for bulk data.
 *
 * Both return base64 text. decrypt() also reads ciphertexts written by
 * earlier versions of this class (unsalted BLAKE2b key, any key length), so
 * stored data can be read and re-encrypted under a strong key.
 */
class Crypt {

  /** Minimum key length in bytes accepted by encrypt(). */
  public const MIN_KEY_BYTES = 32;

  /** Leading bytes of a salted ciphertext from encrypt(). */
  private const KEY_MAGIC = "TPC\x02";

  /** Leading bytes of a ciphertext from encryptWithPassphrase(). */
  private const PASSPHRASE_MAGIC = "TPP\x01";

  /** Per-message salt length. */
  private const SALT_BYTES = 16;

  /** Domain separation string for the per-message key. */
  private const KEY_CONTEXT = 'taphra/crypt/v2';

  /** Argon2id cost for passphrase ciphertexts (libsodium's "interactive" level), fixed by the format. */
  private const PWHASH_OPSLIMIT = 2;
  private const PWHASH_MEMLIMIT = 67108864;

  /**
   * Encrypt a string with a secret key.
   *
   * @param string $input_string Plaintext to encrypt
   * @param string $key          Secret key, at least 32 bytes (e.g. bin2hex(random_bytes(32)))
   * @return string              base64 text: marker, salt, nonce and ciphertext
   * @throws \InvalidArgumentException when the key is shorter than 32 bytes
   */
  static function encrypt(string $input_string, string $key): string {
    if (strlen($key) < self::MIN_KEY_BYTES) {
      throw new \InvalidArgumentException(
        'Crypt::encrypt() needs a key of at least ' . self::MIN_KEY_BYTES . ' bytes, got ' . strlen($key)
        . '. Generate one with bin2hex(random_bytes(32)) (or php taphra key:generate),'
        . ' or use Crypt::encryptWithPassphrase() for a typed passphrase.'
      );
    }
    $salt     = random_bytes(self::SALT_BYTES);
    $nonce    = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $keyBytes = self::messageKey($key, $salt);
    $cipher   = sodium_crypto_secretbox($input_string, $nonce, $keyBytes);
    sodium_memzero($keyBytes);
    return base64_encode(self::KEY_MAGIC . $salt . $nonce . $cipher);
  }

  /**
   * Decrypt a string produced by Crypt::encrypt(), including ciphertexts made
   * by earlier versions of this class (which accepted keys of any length).
   *
   * @param string $encrypted_input_string base64 text from encrypt()
   * @param string $key                    The key given to encrypt()
   * @return string|false                  Plaintext, or false on a wrong key or tampered data
   */
  static function decrypt(string $encrypted_input_string, string $key) {
    $decoded = base64_decode($encrypted_input_string, true);
    if ($decoded === false) {
      return false;
    }

    $head = strlen(self::KEY_MAGIC) + self::SALT_BYTES + SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
    if (strlen($decoded) >= $head + SODIUM_CRYPTO_SECRETBOX_MACBYTES
        && strncmp($decoded, self::KEY_MAGIC, strlen(self::KEY_MAGIC)) === 0) {
      $salt     = substr($decoded, strlen(self::KEY_MAGIC), self::SALT_BYTES);
      $nonce    = substr($decoded, strlen(self::KEY_MAGIC) + self::SALT_BYTES, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
      $keyBytes = self::messageKey($key, $salt);
      $plain    = sodium_crypto_secretbox_open(substr($decoded, $head), $nonce, $keyBytes);
      sodium_memzero($keyBytes);
      if ($plain !== false) {
        return $plain;
      }
      // An older ciphertext can start with the same bytes by chance: try that format too.
    }

    return self::decryptLegacy($decoded, $key);
  }

  /**
   * Encrypt a string with a passphrase a person chose. The key is derived with
   * Argon2id and a random salt, both stored in the output.
   *
   * @param string $plaintext  Plaintext to encrypt
   * @param string $passphrase Non-empty passphrase
   * @return string            base64 text: marker, salt, nonce and ciphertext
   * @throws \InvalidArgumentException when the passphrase is empty
   */
  public static function encryptWithPassphrase(string $plaintext, string $passphrase): string {
    if ($passphrase === '') {
      throw new \InvalidArgumentException('Crypt::encryptWithPassphrase() needs a non-empty passphrase.');
    }
    $salt     = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
    $nonce    = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $keyBytes = self::passphraseKey($passphrase, $salt);
    $cipher   = sodium_crypto_secretbox($plaintext, $nonce, $keyBytes);
    sodium_memzero($keyBytes);
    return base64_encode(self::PASSPHRASE_MAGIC . $salt . $nonce . $cipher);
  }

  /**
   * Decrypt a string produced by Crypt::encryptWithPassphrase().
   *
   * @return string|false Plaintext, or false on a wrong passphrase, tampered data or another format
   */
  public static function decryptWithPassphrase(string $ciphertext, string $passphrase) {
    $decoded = base64_decode($ciphertext, true);
    $head    = strlen(self::PASSPHRASE_MAGIC) + SODIUM_CRYPTO_PWHASH_SALTBYTES + SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
    if ($decoded === false || $passphrase === ''
        || strlen($decoded) < $head + SODIUM_CRYPTO_SECRETBOX_MACBYTES
        || strncmp($decoded, self::PASSPHRASE_MAGIC, strlen(self::PASSPHRASE_MAGIC)) !== 0) {
      return false;
    }
    $salt     = substr($decoded, strlen(self::PASSPHRASE_MAGIC), SODIUM_CRYPTO_PWHASH_SALTBYTES);
    $nonce    = substr($decoded, strlen(self::PASSPHRASE_MAGIC) + SODIUM_CRYPTO_PWHASH_SALTBYTES, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $keyBytes = self::passphraseKey($passphrase, $salt);
    $plain    = sodium_crypto_secretbox_open(substr($decoded, $head), $nonce, $keyBytes);
    sodium_memzero($keyBytes);
    return $plain;
  }

  /** Per-message key: keyed BLAKE2b over a context string and the salt, keyed by a hash of the secret. */
  private static function messageKey(string $key, string $salt): string {
    $master = sodium_crypto_generichash($key, '', SODIUM_CRYPTO_GENERICHASH_BYTES);
    $sub    = sodium_crypto_generichash(self::KEY_CONTEXT . $salt, $master, SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    sodium_memzero($master);
    return $sub;
  }

  /**
   * Derive a secretbox key from a passphrase and the message's random salt
   * with Argon2id (2 passes, 64 MiB: deliberately slow). The caller wipes the
   * key with sodium_memzero() after use.
   */
  private static function passphraseKey(string $passphrase, string $salt): string {
    return sodium_crypto_pwhash(
      SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
      $passphrase,
      $salt,
      self::PWHASH_OPSLIMIT,
      self::PWHASH_MEMLIMIT,
      SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
    );
  }

  /** The format written before salted keys: nonce + ciphertext, key = unsalted BLAKE2b of the secret. */
  private static function decryptLegacy(string $decoded, string $key) {
    if (strlen($decoded) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
      return false;
    }
    $nonce    = substr($decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $cipher   = substr($decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $keyBytes = sodium_crypto_generichash($key, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    $plain    = sodium_crypto_secretbox_open($cipher, $nonce, $keyBytes);
    sodium_memzero($keyBytes);
    return $plain;
  }
}
