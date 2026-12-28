<?php
/**
 * The tables of every version of the schema, as they were. An entry is never changed: sites have
 * these tables. A change of `Schema` raises its version and adds an entry here, and
 * `SchemaGuardTest` holds that each older version becomes the newest one.
 *
 * @package IntraPress
 */

return array(
	1 => array(
		'assignments' => "id bigint(20) unsigned NOT NULL auto_increment,
user_id bigint(20) unsigned NOT NULL default '0',
department_id bigint(20) unsigned NOT NULL default '0',
location_id bigint(20) unsigned NOT NULL default '0',
position_id bigint(20) unsigned NOT NULL default '0',
is_primary tinyint(1) NOT NULL default '0',
starts_at datetime NOT NULL,
ends_at datetime default NULL,
PRIMARY KEY  (id),
UNIQUE KEY assignment (user_id,department_id,location_id,position_id,starts_at),
KEY department_location (department_id,location_id),
KEY location_id (location_id)",
	),
	2 => array(
		'assignments' => "id bigint(20) unsigned NOT NULL auto_increment,
user_id bigint(20) unsigned NOT NULL default '0',
department_id bigint(20) unsigned NOT NULL default '0',
location_id bigint(20) unsigned NOT NULL default '0',
position_id bigint(20) unsigned NOT NULL default '0',
is_primary tinyint(1) NOT NULL default '0',
starts_at datetime NOT NULL,
ends_at datetime default NULL,
PRIMARY KEY  (id),
UNIQUE KEY assignment (user_id,department_id,location_id,position_id,starts_at),
KEY department_location (department_id,location_id),
KEY location_id (location_id)",
		'audit_log'   => "id bigint(20) unsigned NOT NULL auto_increment,
created_at datetime NOT NULL,
actor_id bigint(20) unsigned NOT NULL default '0',
origin varchar(20) NOT NULL default '',
action varchar(50) NOT NULL default '',
object_type varchar(50) NOT NULL default '',
object_id bigint(20) unsigned NOT NULL default '0',
user_id bigint(20) unsigned NOT NULL default '0',
old_values text NOT NULL,
new_values text NOT NULL,
PRIMARY KEY  (id),
KEY created_at (created_at,id),
KEY actor_id (actor_id,created_at,id),
KEY user_id (user_id,created_at,id),
KEY object (object_type,object_id,created_at,id),
KEY action (action,created_at,id)",
	),
);
