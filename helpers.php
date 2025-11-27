<?php
function tcf_normalize_ticket_key( $number ) {
    // 1.2345 -> "1.23", 1.00 -> "1"
    return rtrim( rtrim( sprintf( '%.2F', (float) $number ), '0' ), '.' );
}
