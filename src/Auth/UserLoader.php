<?php

namespace StoneScriptPHP\Auth;

/**
 * User Loader
 *
 * Loads full user data for the authenticated user. The data comes from a
 * PostgreSQL function called through Database::fn() (directly, or through a
 * generated `Fn*` model class). There is no database connection parameter:
 * the framework has one database API, Database::fn().
 *
 * Example usage:
 *   // A generated model for `get_user_by_id(p_user_id)`
 *   $dbUser = UserLoader::loadWithFunction(auth(), FnGetUserById::class);
 *
 *   // Or any loader that calls Database::fn() itself
 *   $dbUser = UserLoader::load(auth(), function (AuthenticatedUser $user) {
 *       return Database::fn('get_user_by_id', [$user->user_id])[0] ?? null;
 *   });
 */
class UserLoader
{
    /**
     * Load user data with a loader callable.
     *
     * @param AuthenticatedUser $user The authenticated user from JWT
     * @param callable $loaderFn fn(AuthenticatedUser): array|object|null
     * @return array|object|null User data, or null when the loader fails
     */
    public static function load(AuthenticatedUser $user, callable $loaderFn): array|object|null
    {
        try {
            return $loaderFn($user);
        } catch (\Exception $e) {
            log_error('UserLoader: Failed to load user - ' . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return null;
        }
    }

    /**
     * Load user data with a generated database function class.
     *
     * Example:
     *   $dbUser = UserLoader::loadWithFunction(auth(), FnGetUserById::class);
     *
     * @param AuthenticatedUser $user The authenticated user from JWT
     * @param string $functionClass Database function class name (e.g., FnGetUserById::class)
     * @param string $method Static method to call with the user id (default: 'run')
     * @return mixed User data from the database function, or null when it fails
     */
    public static function loadWithFunction(
        AuthenticatedUser $user,
        string $functionClass,
        string $method = 'run'
    ): mixed {
        try {
            if (!class_exists($functionClass)) {
                log_error("UserLoader: Function class $functionClass does not exist");
                return null;
            }

            if (!method_exists($functionClass, $method)) {
                log_error("UserLoader: Method $method does not exist on $functionClass");
                return null;
            }

            return $functionClass::$method($user->user_id);
        } catch (\Exception $e) {
            log_error('UserLoader: Failed to load user with function - ' . \StoneScriptPHP\Persistence\LogSanitizer::describe($e));
            return null;
        }
    }

    /**
     * Load user data and merge it over the JWT claims (database data wins).
     *
     * @param AuthenticatedUser $user The authenticated user from JWT
     * @param callable $loaderFn fn(AuthenticatedUser): array|object|null
     * @return array Merged user data
     */
    public static function loadAndMerge(AuthenticatedUser $user, callable $loaderFn): array
    {
        $jwtData = $user->toArray();
        $dbData = self::load($user, $loaderFn);

        if ($dbData === null) {
            return $jwtData;
        }

        if (is_object($dbData)) {
            $dbData = (array) $dbData;
        }

        return array_merge($jwtData, $dbData);
    }
}
