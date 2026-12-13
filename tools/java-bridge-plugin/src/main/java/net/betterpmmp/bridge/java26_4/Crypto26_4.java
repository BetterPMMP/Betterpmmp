/*
 * BetterViaBedrock - BetterPMMP's Java bridge, a plugin for ViaProxy.
 * GPL-3.0-or-later. Powered by ViaProxy, ViaVersion and ViaBedrock (GPL-3.0); their licences and credits apply.
 */
package net.betterpmmp.bridge.java26_4;

import javax.crypto.KeyAgreement;
import javax.crypto.Mac;
import javax.crypto.spec.SecretKeySpec;
import java.io.ByteArrayOutputStream;
import java.nio.ByteBuffer;
import java.nio.charset.StandardCharsets;
import java.security.KeyFactory;
import java.security.KeyPair;
import java.security.PublicKey;
import java.security.spec.X509EncodedKeySpec;
import java.util.Arrays;
import java.util.Random;

/**
 * The key schedule of the Java 26.4 login (server side "A", client side "B"), written to the behaviour of the
 * 26.4 server: X25519 shared secret, HKDF-SHA256 with salt = session salt + fixed salt, AES keys
 * "a_to_b;"/"b_to_a;" + connection parameters, HMAC keys "authenticate;"/"verify;" + peer names,
 * the client's integrity signature, IVs from java.util.Random seeded with the signature, and the session
 * server id (base32hex of the first 25 bytes of the authentication HMAC).
 */
public final class Crypto26_4 {

    private static final byte[] SALT = concat(longBytes(3195254534265565831L), longBytes(8302438179253405948L), longBytes(6794457759077931664L));

    private Crypto26_4() {
    }

    public record Session(byte[] serverToClientKey, byte[] clientToServerKey, byte[] integrity, byte[] serverToClientIv, byte[] clientToServerIv, String serverId) {
    }

    public static Session derive(final KeyPair server, final byte[] clientKeyBytes, final long salt, final String serverName, final String clientName, final int protocol) throws Exception {
        final PublicKey clientKey = KeyFactory.getInstance("XDH").generatePublic(new X509EncodedKeySpec(clientKeyBytes));
        final KeyAgreement agreement = KeyAgreement.getInstance("XDH");
        agreement.init(server.getPrivate());
        agreement.doPhase(clientKey, true);
        final byte[] shared = agreement.generateSecret();

        final String connectionParams = "a=" + serverName + ";b=" + clientName + ";protocol=" + protocol;
        final String authParams = "a=" + serverName + ";b=" + clientName;
        final byte[] prk = hmac(concat(longBytes(salt), SALT), shared);
        final byte[] s2c = expand(prk, "a_to_b;" + connectionParams, 16);
        final byte[] c2s = expand(prk, "b_to_a;" + connectionParams, 16);
        final byte[] authKey = expand(prk, "authenticate;" + authParams, 32);
        final byte[] integrityKey = expand(prk, "verify;" + authParams, 32);

        final byte[] serverKey = server.getPublic().getEncoded();
        final ByteArrayOutputStream digest = new ByteArrayOutputStream();
        digest.write(ByteBuffer.allocate(4).putInt(protocol).array());
        digest.write('+');
        digest.write(longBytes(salt));
        digest.write('+');
        digest.write(1); // authentication requested
        digest.write('+');
        digest.write(serverName.getBytes(StandardCharsets.UTF_8));
        digest.write('+');
        digest.write(serverKey);
        digest.write('+');
        digest.write(clientName.getBytes(StandardCharsets.UTF_8));
        digest.write('+');
        digest.write(clientKeyBytes);
        final byte[] integrity = hmac(integrityKey, digest.toByteArray());

        final Random ivRandom = new Random(Arrays.hashCode(integrity));
        final byte[] ivS2C = new byte[16];
        final byte[] ivC2S = new byte[16];
        ivRandom.nextBytes(ivS2C);
        ivRandom.nextBytes(ivC2S);

        final ByteArrayOutputStream authData = new ByteArrayOutputStream();
        authData.write(serverKey);
        authData.write('+');
        authData.write(clientKeyBytes);
        final String serverId = base32Hex(Arrays.copyOf(hmac(authKey, authData.toByteArray()), 25));
        return new Session(s2c, c2s, integrity, ivS2C, ivC2S, serverId);
    }

    static byte[] hmac(final byte[] key, final byte[] data) throws Exception {
        final Mac mac = Mac.getInstance("HmacSHA256");
        mac.init(new SecretKeySpec(key, "HmacSHA256"));
        return mac.doFinal(data);
    }

    /** HKDF-Expand for up to one SHA-256 block. */
    static byte[] expand(final byte[] prk, final String info, final int length) throws Exception {
        final Mac mac = Mac.getInstance("HmacSHA256");
        mac.init(new SecretKeySpec(prk, "HmacSHA256"));
        mac.update(info.getBytes(StandardCharsets.UTF_8));
        mac.update((byte) 1);
        return Arrays.copyOf(mac.doFinal(), length);
    }

    static byte[] longBytes(final long value) {
        return ByteBuffer.allocate(8).putLong(value).array();
    }

    static byte[] concat(final byte[]... parts) {
        int length = 0;
        for (final byte[] part : parts) {
            length += part.length;
        }
        final byte[] out = new byte[length];
        int offset = 0;
        for (final byte[] part : parts) {
            System.arraycopy(part, 0, out, offset, part.length);
            offset += part.length;
        }
        return out;
    }

    /** RFC 4648 base32 with the extended hex alphabet, as Apache Commons Codec writes it. */
    static String base32Hex(final byte[] data) {
        final char[] alphabet = "0123456789ABCDEFGHIJKLMNOPQRSTUV".toCharArray();
        final StringBuilder out = new StringBuilder();
        int buffer = 0;
        int bits = 0;
        for (final byte b : data) {
            buffer = (buffer << 8) | (b & 0xFF);
            bits += 8;
            while (bits >= 5) {
                out.append(alphabet[(buffer >> (bits - 5)) & 31]);
                bits -= 5;
            }
        }
        if (bits > 0) {
            out.append(alphabet[(buffer << (5 - bits)) & 31]);
        }
        while (out.length() % 8 != 0) {
            out.append('=');
        }
        return out.toString();
    }
}
