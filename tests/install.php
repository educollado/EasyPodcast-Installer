<?php

declare(strict_types=1);

// Cargamos las funciones del instalador sin imprimir su pantalla inicial.
ob_start();
require dirname(__DIR__) . '/instalar.php';
ob_end_clean();

$fixture = sys_get_temp_dir() . '/ep_test_' . bin2hex(random_bytes(8));
mkdir($fixture, 0700);

try {
    // Un trigger contiene varios puntos y coma dentro de una misma sentencia.
    $schema = $fixture . '/schema.sql';
    $database = $fixture . '/database';
    file_put_contents($schema, <<<'SQL'
        CREATE TABLE episodes (title TEXT);
        CREATE TABLE event_log (title TEXT);
        CREATE TRIGGER episode_added AFTER INSERT ON episodes BEGIN
            INSERT INTO event_log VALUES (NEW.title);
            INSERT INTO event_log VALUES ('published');
        END;
        SQL);
    createDatabase($schema, $database);
    $pdo = new PDO('sqlite:' . $database);
    $pdo->exec("INSERT INTO episodes VALUES ('episode')");
    if ($pdo->query('SELECT title FROM event_log ORDER BY rowid')->fetchAll(PDO::FETCH_COLUMN) !== ['episode', 'published']) {
        throw new RuntimeException('El trigger del esquema no se instaló completo.');
    }

    // Si una sentencia falla, la instalación debe abandonar la preparación.
    file_put_contents($schema, 'CREATE TABLE valid (id INTEGER); SENTENCIA INVALIDA;');
    try {
        createDatabase($schema, $fixture . '/invalid');
        throw new RuntimeException('El instalador aceptó un esquema inválido.');
    } catch (PDOException $expected) {
        // PDO debe comunicar el error al asistente.
    }

    // Una base en una subcarpeta también debe impedir el borrado previo.
    mkdir($fixture . '/backup');
    file_put_contents($fixture . '/backup/' . DB_FILE, 'datos de prueba');
    try {
        assertSafeToDelete($fixture);
    } catch (RuntimeException $expected) {
        if (file_get_contents($fixture . '/backup/' . DB_FILE) === 'datos de prueba') {
            echo "Esquema SQLite y protección de bases existentes correctos.\n";
            return;
        }
    }
    throw new RuntimeException('El instalador no protegió la base existente.');
} finally {
    deleteRecursive($fixture);
}
