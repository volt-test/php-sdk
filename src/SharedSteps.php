<?php

namespace VoltTest;

/**
 * Steps that several scenarios share, such as a login. Add them with Steps::include().
 *
 * Example: final class LoginSteps implements SharedSteps
 * {
 *     public function steps(Steps $s): void
 *     {
 *         $s->step('Login')->post('/login');
 *     }
 * }
 */
interface SharedSteps
{
    /**
     * Adds the steps, as Scenario::steps() does. A relative multipart file path is read from the
     * folder of the class's own file.
     *
     * Example: $s->step('Login')->post('/login')->form(['email' => 'user@example.com', 'password' => 'secret']);
     */
    public function steps(Steps $s): void;
}
