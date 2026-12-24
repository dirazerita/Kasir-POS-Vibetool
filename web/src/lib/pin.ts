import { hmac } from '@noble/hashes/hmac.js'
import { pbkdf2Async } from '@noble/hashes/pbkdf2.js'
import { sha256 } from '@noble/hashes/sha2.js'
import { bytesToHex, utf8ToBytes } from '@noble/hashes/utils.js'

/** Kembaran server/app/Support/Pin.php. Ditulis tanpa WebCrypto supaya jalan juga di http jaringan lokal. */
export const ROUNDS = 60000
export const sha = (s: string) => bytesToHex(sha256(utf8ToBytes(s)))
export const pinKey = async (pin: string, salt: string) => bytesToHex(await pbkdf2Async(sha256, utf8ToBytes(pin), utf8ToBytes(salt), { c: ROUNDS, dkLen: 32, asyncTick: 20 }))
export const sign = (key: string, msg: string) => bytesToHex(hmac(sha256, utf8ToBytes(key), utf8ToBytes(msg)))
export const opMessage = (id: string, type: string, payload: string) => `op|${id}|${type}|${sha(payload)}`
