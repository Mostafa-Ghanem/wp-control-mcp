<?php
/**
 * MU1: walks the container of a JPEG, PNG, GIF or WebP file. It decodes nothing.
 *
 * parse() returns array( 'clean' => the file without metadata and without appended data,
 * 'animated' => bool, 'pixels' => the largest frame or canvas ) or null when the file is not well formed.
 *
 * Needed besides the re-encode: the Imagick editor of WordPress keeps EXIF (GPS) when it saves.
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Media_Image {
	/* Only these PNG chunks are kept. Everything else is metadata or unknown. */
	const PNG_CHUNKS = array( 'IHDR', 'PLTE', 'IDAT', 'IEND', 'tRNS', 'gAMA', 'cHRM', 'sRGB', 'iCCP', 'pHYs', 'sBIT', 'bKGD', 'cICP' );

	public static function parse( $data, $mime ) {
		if ( ! is_string( $data ) ) {
			return null;
		}
		switch ( $mime ) {
			case 'image/jpeg':
				return self::jpeg( $data );
			case 'image/png':
				return self::png( $data );
			case 'image/gif':
				return self::gif( $data );
			case 'image/webp':
				return self::webp( $data );
		}
		return null;
	}

	private static function result( $clean, $animated = false, $pixels = 0 ) {
		return array( 'clean' => $clean, 'animated' => $animated, 'pixels' => $pixels );
	}

	/*
	 * JPEG: drop comments and APP segments except JFIF, the colour profile and Adobe. Stop at the first end marker.
	 * The frame is measured here, because getimagesize() can be led past the frame that a decoder uses.
	 */
	private static function jpeg( $data ) {
		$size = strlen( $data );
		if ( "\xff\xd8" !== substr( $data, 0, 2 ) ) {
			return null;
		}
		$out    = "\xff\xd8";
		$pos    = 2;
		$pixels = 0;
		while ( $pos + 1 < $size && "\xff" === $data[ $pos ] ) {
			while ( $pos + 1 < $size && "\xff" === $data[ $pos + 1 ] ) {
				++$pos;
			}
			if ( $pos + 1 >= $size ) {
				return null;
			}
			$marker = ord( $data[ $pos + 1 ] );
			$pos   += 2;
			if ( 0xd9 === $marker ) {
				return $pixels ? self::result( $out . "\xff\xd9", false, $pixels ) : null;
			}
			// Markers without a length do not belong between segments, and readers disagree about what follows them.
			if ( $marker < 0xc0 || ( $marker >= 0xd0 && $marker <= 0xd8 ) || $pos + 2 > $size ) {
				return null;
			}
			$length = ( ord( $data[ $pos ] ) << 8 ) | ord( $data[ $pos + 1 ] );
			if ( $length < 2 || $pos + $length > $size ) {
				return null;
			}
			$segment = substr( $data, $pos, $length );
			$body    = (string) substr( $segment, 2 );
			$pos    += $length;
			if ( $marker <= 0xcf && ! in_array( $marker, array( 0xc4, 0xc8, 0xcc ), true ) ) {
				if ( $pixels || $length < 8 ) {
					return null;
				}
				$pixels = self::number( $body, 1, 2, true ) * self::number( $body, 3, 2, true );
			}
			$keep    = 0xfe !== $marker && ( $marker < 0xe0 || $marker > 0xef )
				|| ( 0xe0 === $marker && 0 === strpos( $body, "JFIF\0" ) )
				|| ( 0xe2 === $marker && 0 === strpos( $body, "ICC_PROFILE\0" ) )
				|| ( 0xee === $marker && 0 === strpos( $body, 'Adobe' ) );
			if ( $keep ) {
				$out .= "\xff" . chr( $marker ) . $segment;
			}
			if ( 0xda === $marker ) {
				// Compressed data ends at the next marker that is not a stuffed byte, a restart or a fill byte.
				if ( 1 !== preg_match( '/\xff[^\x00\xd0-\xd7\xff]/', $data, $found, PREG_OFFSET_CAPTURE, $pos ) ) {
					return null;
				}
				$out .= substr( $data, $pos, $found[0][1] - $pos );
				$pos  = $found[0][1];
			}
		}
		return null;
	}

	private static function png( $data ) {
		$size = strlen( $data );
		if ( "\x89PNG\r\n\x1a\n" !== substr( $data, 0, 8 ) ) {
			return null;
		}
		$out      = substr( $data, 0, 8 );
		$pos      = 8;
		$animated = false;
		$pixels   = 0;
		while ( $pos + 12 <= $size ) {
			$length = self::number( $data, $pos, 4, true );
			$type   = substr( $data, $pos + 4, 4 );
			if ( $length > $size - $pos - 12 ) {
				return null;
			}
			if ( 'IHDR' === $type ) {
				if ( 13 !== $length || $pixels ) {
					return null;
				}
				$pixels = self::number( $data, $pos + 8, 4, true ) * self::number( $data, $pos + 12, 4, true );
			}
			if ( 'acTL' === $type || 'fcTL' === $type || 'fdAT' === $type ) {
				$animated = true;
			}
			if ( in_array( $type, self::PNG_CHUNKS, true ) ) {
				$out .= substr( $data, $pos, $length + 12 );
			}
			$pos += $length + 12;
			if ( 'IEND' === $type ) {
				return $pixels ? self::result( $out, $animated, $pixels ) : null;
			}
		}
		return null;
	}

	/* GIF: a frame can be far larger than the screen size that getimagesize() reports, so every frame is measured. */
	private static function gif( $data ) {
		$size = strlen( $data );
		if ( $size < 13 || ( 'GIF87a' !== substr( $data, 0, 6 ) && 'GIF89a' !== substr( $data, 0, 6 ) ) ) {
			return null;
		}
		$flags  = ord( $data[10] );
		$pos    = 13 + ( $flags & 0x80 ? 3 * ( 2 << ( $flags & 7 ) ) : 0 );
		$out    = substr( $data, 0, $pos );
		$pixels = self::number( $data, 6, 2 ) * self::number( $data, 8, 2 );
		$frames = 0;
		while ( $pos < $size ) {
			$start = $pos;
			$block = $data[ $pos ];
			if ( ';' === $block ) {
				return $frames ? self::result( $out . ';', $frames > 1, $pixels ) : null;
			}
			if ( '!' === $block && $pos + 1 < $size ) {
				$keep = "\xf9" === $data[ $pos + 1 ]; // Graphic control: delay and transparency. Comments and XMP go.
				$pos += 2;
			} elseif ( ',' === $block && $pos + 10 <= $size ) {
				$keep   = true;
				$pixels = max( $pixels, self::number( $data, $pos + 5, 2 ) * self::number( $data, $pos + 7, 2 ) );
				$local  = ord( $data[ $pos + 9 ] );
				$pos   += 10 + ( $local & 0x80 ? 3 * ( 2 << ( $local & 7 ) ) : 0 ) + 1; // The last byte: LZW code size.
				++$frames;
			} else {
				return null;
			}
			// Data sub-blocks, closed by an empty one.
			while ( $pos < $size && 0 !== ord( $data[ $pos ] ) ) {
				$pos += ord( $data[ $pos ] ) + 1;
			}
			if ( $pos >= $size ) {
				return null;
			}
			++$pos;
			if ( $keep ) {
				$out .= substr( $data, $start, $pos - $start );
			}
		}
		return null;
	}

	private static function webp( $data ) {
		if ( strlen( $data ) < 20 || 'RIFF' !== substr( $data, 0, 4 ) || 'WEBP' !== substr( $data, 8, 4 ) ) {
			return null;
		}
		$end = self::number( $data, 4, 4 ) + 8;
		if ( $end > strlen( $data ) ) {
			return null;
		}
		$pos      = 12;
		$out      = '';
		$animated = false;
		$pixels   = 0;
		$images   = 0;
		while ( $pos + 8 <= $end ) {
			$type   = substr( $data, $pos, 4 );
			$length = self::number( $data, $pos + 4, 4 );
			if ( $length > $end - $pos - 8 ) {
				return null;
			}
			$body = substr( $data, $pos + 8, $length );
			$pos += 8 + $length + ( $length % 2 );
			if ( 'ANIM' === $type || 'ANMF' === $type ) {
				$animated = true;
				continue;
			}
			if ( 'VP8X' === $type ) {
				if ( $length < 10 ) {
					return null;
				}
				$animated = $animated || (bool) ( ord( $body[0] ) & 0x02 );
				$pixels   = max( $pixels, ( self::number( $body, 4, 3 ) + 1 ) * ( self::number( $body, 7, 3 ) + 1 ) );
				$body[0]  = chr( ord( $body[0] ) & ~0x0c ); // No EXIF and no XMP any more.
			} elseif ( 'VP8 ' === $type ) {
				if ( $length < 10 ) {
					return null;
				}
				$pixels = max( $pixels, ( self::number( $body, 6, 2 ) & 0x3fff ) * ( self::number( $body, 8, 2 ) & 0x3fff ) );
				++$images;
			} elseif ( 'VP8L' === $type ) {
				if ( $length < 5 ) {
					return null;
				}
				$bits   = self::number( $body, 1, 4 );
				$pixels = max( $pixels, ( ( $bits & 0x3fff ) + 1 ) * ( ( ( $bits >> 14 ) & 0x3fff ) + 1 ) );
				++$images;
			} elseif ( 'ALPH' !== $type && 'ICCP' !== $type ) {
				continue;
			}
			$out .= $type . pack( 'V', $length ) . $body . ( $length % 2 ? "\0" : '' );
		}
		if ( ! $animated && 1 !== $images ) {
			return null;
		}
		return self::result( 'RIFF' . pack( 'V', strlen( $out ) + 4 ) . 'WEBP' . $out, $animated, $pixels );
	}

	/* An unsigned integer of $bytes bytes. Little endian unless $big. */
	private static function number( $data, $pos, $bytes, $big = false ) {
		$value = 0;
		for ( $i = 0; $i < $bytes; $i++ ) {
			$value |= ord( $data[ $pos + $i ] ) << ( 8 * ( $big ? $bytes - 1 - $i : $i ) );
		}
		return $value;
	}
}
