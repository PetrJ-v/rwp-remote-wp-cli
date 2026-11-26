@echo off
rem Windows launcher for rwp: finds Python 3 and passes all arguments through.
where py >nul 2>nul
if %errorlevel%==0 (
    py -3 "%~dp0rwp" %*
) else (
    python "%~dp0rwp" %*
)
exit /b %errorlevel%
