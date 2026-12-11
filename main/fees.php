<?php
// fees.php
// Flat online reservation fee, charged once per Stripe checkout.
// It is added to the Stripe charge only — never stored in prenotazioni.
// Keep in sync with ONLINE_RESERVATION_FEE in new_one3.html.
const ONLINE_RESERVATION_FEE_CENTS = 50;
