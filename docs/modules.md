# Modules

A module is a part of the intranet with rights of its own, a value of `Permissions\Module`. The organization, its rights and the audit log are what everything else stands on. The others can be switched off under
**Settings > IntraPress**, each on its own.

| Module | Can be switched off | Option |
| --- | --- | --- |
| `locations`, `departments`, `positions`, `assignments`, `grants`, `audit_log` | No | – |
| `news` | Yes | `intrapress_module_news` |
| `info_pages`, see [info-pages.md](info-pages.md) | Not offered yet: off, without a switch | `intrapress_module_info_pages` |

A module without a content type is not there yet and has no switch. One that is not finished has none either and is off, see `Module::is_offered()`: info pages are being built.

## While a module is off

- **Nobody sees its contents, their files and comments,** not even whoever wrote them, an intranet administrator or a super admin. On every way they are as if they did not exist, see [visibility.md](visibility.md).
- **Nobody has a right in it.** No role gives one, so everything that asks for a right is closed as well: menus, screens, forms, routes of the REST API.
- **What leads readers to its contents is empty or not there:** the blocks and shortcodes show nothing, and an address such as that of the list of an area is one WordPress does not know.
- **Nothing is deleted.** Contents, audiences, granted roles and the entries of the audit log stay. When the module is switched on again, everything is as before, and days that have ended in the meantime have ended.
- The switch itself is in the audit log.

One file stays: if the content was deleted before and was for a committee, whoever uploaded the file still sees it, since nothing says any more of which kind the content was.

**Who may switch.** Whoever may change the settings of the site, with `manage_options`. The switch is in `/wp/v2/settings` as well.

**What counts as off.** A module that is offered is on until somebody switches it off. A stored value that is no choice counts as off: that closes something, the other way around would open it.

**What remains.** WordPress loads the options of a site at once and does not start without them. If a plugin has taken this one out of them, it is asked for by itself. If just that query fails, WordPress takes the option for one that is not
stored, and the module is on. With an object cache that lasts longer than a request it stays so until the option is saved again or the cache is emptied. The rights and audiences of its contents count then as always.

## Adding a module

1. Add the case to `Permissions\Module`, its option to `Options` and both to `Module::option()` and `Module::is_on()`. If its contents have a sender and an audience, it belongs into `Module::is_content()`: then each role has the same rights in it as for news, and
   its capabilities stand in `Capabilities` as those of news do. As long as it is not finished, `Module::is_offered()` says no.
2. Add the option to the choices in `Audit\WordPress_Changes` with a field of its own, and its name to `Admin\Settings_Screen`.
3. **Register its content types also while it is off,** with `intrapress_module` and the taxonomy of the audience, see [audiences.md](audiences.md#connecting-a-content-type). WordPress takes a file or comment on a content of a
   type it does not know for one that belongs to nothing, and shows it to everybody. What they show to nobody anyway, such as menus and routes, can depend on `Module::is_on()`.
4. Nothing else has to ask whether the module is on: `Permissions\Access` gives no right in it, and `Visibility\Reader` shows nothing of it.

`ModulesTest` takes the modules from the plugin and tries each of them. The other tests run with every module on, also with one that is not offered yet, and `LeakTest` asks on every way with a module that is off, as the author of a content and as the intranet administrator.

## Counterparts in WordPress

| Here | WordPress |
| --- | --- |
| The switch | A setting of the site with a box, as under **Settings > Discussion** |
| Contents stay | Deactivating a plugin deletes nothing |
