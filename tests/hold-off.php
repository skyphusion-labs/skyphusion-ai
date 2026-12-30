<?php
/**
 * No hold for the tests that are not about it (issue 426).
 *
 * The saved values of the hold are read from the database once for a request.
 * This puts a kept read in its place: the confirmed address is always the
 * address of now. embed-hold-test.php drops it and uses the real read.
 */
class Hold_Off implements ArrayAccess
{
    public function offsetExists($name): bool
    {
        return true;
    }
    #[ReturnTypeWillChange]
    public function offsetGet($name)
    {
        return 'key' === $name ? skyphusion_ai_embed_site_key() : false;
    }
    public function offsetSet($name, $value): void
    {
    }
    public function offsetUnset($name): void
    {
    }
}

function hold_off()
{
    $kept = array('until' => PHP_INT_MAX, 'saved' => new Hold_Off());
    $GLOBALS['skyphusion_ai_embed_hold_kept'] = array(0 => $kept, 1 => $kept);
}
hold_off();
