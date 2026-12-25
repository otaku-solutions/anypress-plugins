<?php

namespace HeadlessFluentCart\Customer;

/**
 * Thrown in place of ending the request. An Error, not an Exception, so FluentCart's own catch blocks let it
 * through.
 */
final class Stopped extends \Error
{
}
