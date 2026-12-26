#!/bin/bash
# Creates the database the tests use and may empty at any time.
set -e

mysql --protocol=socket -uroot -p"$MYSQL_ROOT_PASSWORD" <<SQL
CREATE DATABASE IF NOT EXISTS hrms_test;
GRANT ALL PRIVILEGES ON hrms_test.* TO '$MYSQL_USER'@'%';
SQL
