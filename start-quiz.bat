@echo off
php -S localhost:8000 -t quiz
start "" http://localhost:8000/
exit