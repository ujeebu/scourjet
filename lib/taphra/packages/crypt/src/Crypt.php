<?php
namespace Taphra;

/*

Taphra (http://www.taphra.com)

*/
class Crypt {

  /**
   * Encrypts a string using libsodium authenticated encryption (XSalsa20-Poly1305).
   * The key is stretched to 32 bytes via BLAKE2b; a random 24-byte nonce is prepended
   * to the ciphertext before base64-encoding so every call produces a unique output.
   *
   * NOTE: ciphertexts produced by the old mcrypt/ECB implementation are NOT compatible
   * with this method. Re-encrypt any stored data after deploying this change.
   *
   * @param string $input_string Plaintext to encrypt
   * @param string $key          Secret passphrase (any length)
   * @return string              base64-encoded nonce + ciphertext
   */
  static function encrypt(string $input_string, string $key): string {
    $keyBytes = sodium_crypto_generichash($key, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    $nonce    = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $cipher   = sodium_crypto_secretbox($input_string, $nonce, $keyBytes);
    sodium_memzero($keyBytes);
    return base64_encode($nonce . $cipher);
  }

  /**
   * Decrypts a string produced by Crypt::encrypt().
   *
   * @param string $encrypted_input_string base64-encoded nonce + ciphertext
   * @param string $key                    Secret passphrase (must match encrypt call)
   * @return string|false                  Plaintext, or false on failure / tampered data
   */
  static function decrypt(string $encrypted_input_string, string $key) {
    $decoded = base64_decode($encrypted_input_string, true);
    if ($decoded === false || strlen($decoded) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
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
