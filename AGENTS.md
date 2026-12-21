# Contao compatibility

When adding or changing a general-purpose Contao helper, verify its behavior on every supported Contao release line. Currently this includes 5.3, 5.7 and 6.x.

For behavior that depends on Contao markup, JavaScript or application code, add or extend a regression test that exercises the helper against a real Managed Edition. Check that CI runs the test on each supported line. If CI skips the test or omits a line, run the missing cases locally and report the versions tested and any gaps.
