<?php

declare(strict_types=1);

/**
 * PIN-gated destructive actions on Settings → System management.
 */
function settingsProcessDestructiveSystemPosts(string $redirectUrl): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return;
    }

    $isDestructive = isset($_POST['delete_all'])
        || isset($_POST['delete_all_products'])
        || isset($_POST['reset_quantities'])
        || isset($_POST['delete_database_backup']);

    if (!$isDestructive) {
        return;
    }

    require_once __DIR__ . '/../manager_pin_helper.php';

    $pinErr = managerVoidPinErrorMessage($_POST['manager_pin'] ?? null);
    if ($pinErr !== null) {
        $_SESSION['settings_flash_error'] = $pinErr;
        header('Location: ' . $redirectUrl);
        exit;
    }

    $posDbPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'pos.db';

    try {
        if (isset($_POST['delete_database_backup'])) {
            require_once __DIR__ . '/../database_backup_helper.php';
            $folder = (string) ($_POST['backup_folder'] ?? '');
            if (deleteDatabaseBackup($folder)) {
                $_SESSION['settings_flash_success'] = 'Backup deleted.';
            } else {
                $_SESSION['settings_flash_error'] = 'Could not delete backup.';
            }
            header('Location: ' . $redirectUrl);
            exit;
        }

        if (isset($_POST['delete_all'])) {
            require_once __DIR__ . '/../pos_reset_helper.php';
            $db = new PDO('sqlite:' . $posDbPath);
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $db->exec('PRAGMA foreign_keys = OFF');
            posDbResetAllTransactions($db);
            $db->exec('PRAGMA foreign_keys = ON');
            $_SESSION['settings_flash_success'] = 'All records have been deleted successfully.';
            header('Location: ' . $redirectUrl);
            exit;
        }

        if (isset($_POST['delete_all_products'])) {
            $db = new PDO('sqlite:' . $posDbPath);
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $db->exec('PRAGMA foreign_keys = OFF');
            $db->exec('DELETE FROM products');
            $db->exec('PRAGMA foreign_keys = ON');
            $_SESSION['settings_flash_success'] = 'All products have been deleted successfully.';
            header('Location: ' . $redirectUrl);
            exit;
        }

        if (isset($_POST['reset_quantities'])) {
            $db = new PDO('sqlite:' . $posDbPath);
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $db->exec('UPDATE products SET quantity = 0');
            $_SESSION['settings_flash_success'] = 'All product quantities have been reset to zero.';
            header('Location: ' . $redirectUrl);
            exit;
        }
    } catch (Throwable $e) {
        $_SESSION['settings_flash_error'] = 'Error: ' . $e->getMessage();
        header('Location: ' . $redirectUrl);
        exit;
    }
}
