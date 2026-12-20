DROP TABLE IF EXISTS bbs_user;
CREATE TABLE bbs_user (
  uid INTEGER PRIMARY KEY AUTOINCREMENT,
  gid INTEGER NOT NULL DEFAULT 0,
  email TEXT NOT NULL DEFAULT '',
  username TEXT NOT NULL DEFAULT '',
  realname TEXT NOT NULL DEFAULT '',
  password TEXT NOT NULL DEFAULT '',
  password_sms TEXT NOT NULL DEFAULT '',
  salt TEXT NOT NULL DEFAULT '',
  mobile TEXT NOT NULL DEFAULT '',
  qq TEXT NOT NULL DEFAULT '',
  threads INTEGER NOT NULL DEFAULT 0,
  posts INTEGER NOT NULL DEFAULT 0,
  credits INTEGER NOT NULL DEFAULT 0,
  golds INTEGER NOT NULL DEFAULT 0,
  rmbs INTEGER NOT NULL DEFAULT 0,
  create_ip INTEGER NOT NULL DEFAULT 0,
  create_date INTEGER NOT NULL DEFAULT 0,
  login_ip INTEGER NOT NULL DEFAULT 0,
  login_date INTEGER NOT NULL DEFAULT 0,
  logins INTEGER NOT NULL DEFAULT 0,
  avatar INTEGER NOT NULL DEFAULT 0
);
CREATE UNIQUE INDEX bbs_user_username ON bbs_user(username);
CREATE UNIQUE INDEX bbs_user_email ON bbs_user(email);
CREATE INDEX bbs_user_gid ON bbs_user(gid);
INSERT INTO bbs_user (uid, gid, email, username, password, salt) VALUES (1, 1, 'admin@admin.com', 'admin', 'd98bb50e808918dd45a8d92feafc4fa3', '123456');

DROP TABLE IF EXISTS bbs_group;
CREATE TABLE bbs_group (
  gid INTEGER PRIMARY KEY,
  name TEXT NOT NULL DEFAULT '',
  creditsfrom INTEGER NOT NULL DEFAULT 0,
  creditsto INTEGER NOT NULL DEFAULT 0,
  allowread INTEGER NOT NULL DEFAULT 0,
  allowthread INTEGER NOT NULL DEFAULT 0,
  allowpost INTEGER NOT NULL DEFAULT 0,
  allowattach INTEGER NOT NULL DEFAULT 0,
  allowdown INTEGER NOT NULL DEFAULT 0,
  allowtop INTEGER NOT NULL DEFAULT 0,
  allowupdate INTEGER NOT NULL DEFAULT 0,
  allowdelete INTEGER NOT NULL DEFAULT 0,
  allowmove INTEGER NOT NULL DEFAULT 0,
  allowbanuser INTEGER NOT NULL DEFAULT 0,
  allowdeleteuser INTEGER NOT NULL DEFAULT 0,
  allowviewip INTEGER NOT NULL DEFAULT 0
);
INSERT INTO bbs_group (gid, name, creditsfrom, creditsto, allowread, allowthread, allowpost, allowattach, allowdown, allowtop, allowupdate, allowdelete, allowmove, allowbanuser, allowdeleteuser, allowviewip) VALUES (0, '游客组', 0, 0, 1, 0, 1, 0, 1, 0, 0, 0, 0, 0, 0, 0);
INSERT INTO bbs_group (gid, name, creditsfrom, creditsto, allowread, allowthread, allowpost, allowattach, allowdown, allowtop, allowupdate, allowdelete, allowmove, allowbanuser, allowdeleteuser, allowviewip) VALUES (1, '管理员组', 0, 0, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1);
INSERT INTO bbs_group (gid, name, creditsfrom, creditsto, allowread, allowthread, allowpost, allowattach, allowdown, allowtop, allowupdate, allowdelete, allowmove, allowbanuser, allowdeleteuser, allowviewip) VALUES (2, '超级版主组', 0, 0, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1);
INSERT INTO bbs_group (gid, name, creditsfrom, creditsto, allowread, allowthread, allowpost, allowattach, allowdown, allowtop, allowupdate, allowdelete, allowmove, allowbanuser, allowdeleteuser, allowviewip) VALUES (4, '版主组', 0, 0, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 0, 1);
INSERT INTO bbs_group (gid, name, creditsfrom, creditsto, allowread, allowthread, allowpost, allowattach, allowdown, allowtop, allowupdate, allowdelete, allowmove, allowbanuser, allowdeleteuser, allowviewip) VALUES (5, '实习版主组', 0, 0, 1, 1, 1, 1, 1, 1, 1, 0, 1, 0, 0, 0);
INSERT INTO bbs_group (gid, name, creditsfrom, creditsto, allowread, allowthread, allowpost, allowattach, allowdown, allowtop, allowupdate, allowdelete, allowmove, allowbanuser, allowdeleteuser, allowviewip) VALUES (6, '待验证用户组', 0, 0, 1, 0, 1, 0, 1, 0, 0, 0, 0, 0, 0, 0);
INSERT INTO bbs_group (gid, name, creditsfrom, creditsto, allowread, allowthread, allowpost, allowattach, allowdown, allowtop, allowupdate, allowdelete, allowmove, allowbanuser, allowdeleteuser, allowviewip) VALUES (7, '禁止用户组', 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0);
INSERT INTO bbs_group (gid, name, creditsfrom, creditsto, allowread, allowthread, allowpost, allowattach, allowdown, allowtop, allowupdate, allowdelete, allowmove, allowbanuser, allowdeleteuser, allowviewip) VALUES (101, '会员', 0, 10000000, 1, 1, 1, 1, 1, 0, 0, 0, 0, 0, 0, 0);

DROP TABLE IF EXISTS bbs_forum;
CREATE TABLE bbs_forum (
  fid INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL DEFAULT '',
  `rank` INTEGER NOT NULL DEFAULT 0,
  threads INTEGER NOT NULL DEFAULT 0,
  todayposts INTEGER NOT NULL DEFAULT 0,
  todaythreads INTEGER NOT NULL DEFAULT 0,
  brief TEXT NOT NULL DEFAULT '',
  announcement TEXT NOT NULL DEFAULT '',
  accesson INTEGER NOT NULL DEFAULT 0,
  orderby INTEGER NOT NULL DEFAULT 0,
  create_date INTEGER NOT NULL DEFAULT 0,
  icon INTEGER NOT NULL DEFAULT 0,
  moduids TEXT NOT NULL DEFAULT '',
  seo_title TEXT NOT NULL DEFAULT '',
  seo_keywords TEXT NOT NULL DEFAULT ''
);
INSERT INTO bbs_forum (fid, name, brief) VALUES (1, '默认版块', '默认版块介绍');

DROP TABLE IF EXISTS bbs_forum_access;
CREATE TABLE bbs_forum_access (
  fid INTEGER NOT NULL DEFAULT 0,
  gid INTEGER NOT NULL DEFAULT 0,
  allowread INTEGER NOT NULL DEFAULT 0,
  allowthread INTEGER NOT NULL DEFAULT 0,
  allowpost INTEGER NOT NULL DEFAULT 0,
  allowattach INTEGER NOT NULL DEFAULT 0,
  allowdown INTEGER NOT NULL DEFAULT 0,
  PRIMARY KEY (fid, gid)
);

DROP TABLE IF EXISTS bbs_thread;
CREATE TABLE bbs_thread (
  fid INTEGER NOT NULL DEFAULT 0,
  tid INTEGER PRIMARY KEY AUTOINCREMENT,
  top INTEGER NOT NULL DEFAULT 0,
  uid INTEGER NOT NULL DEFAULT 0,
  userip INTEGER NOT NULL DEFAULT 0,
  subject TEXT NOT NULL DEFAULT '',
  create_date INTEGER NOT NULL DEFAULT 0,
  last_date INTEGER NOT NULL DEFAULT 0,
  views INTEGER NOT NULL DEFAULT 0,
  posts INTEGER NOT NULL DEFAULT 0,
  images INTEGER NOT NULL DEFAULT 0,
  files INTEGER NOT NULL DEFAULT 0,
  mods INTEGER NOT NULL DEFAULT 0,
  closed INTEGER NOT NULL DEFAULT 0,
  firstpid INTEGER NOT NULL DEFAULT 0,
  lastuid INTEGER NOT NULL DEFAULT 0,
  lastpid INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX bbs_thread_lastpid ON bbs_thread(lastpid);
CREATE INDEX bbs_thread_fid_tid ON bbs_thread(fid, tid);
CREATE INDEX bbs_thread_fid_lastpid ON bbs_thread(fid, lastpid);

DROP TABLE IF EXISTS bbs_thread_top;
CREATE TABLE bbs_thread_top (
  fid INTEGER NOT NULL DEFAULT 0,
  tid INTEGER PRIMARY KEY,
  top INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX bbs_thread_top_top_tid ON bbs_thread_top(top, tid);
CREATE INDEX bbs_thread_top_fid_top ON bbs_thread_top(fid, top);

DROP TABLE IF EXISTS bbs_post;
CREATE TABLE bbs_post (
  tid INTEGER NOT NULL DEFAULT 0,
  pid INTEGER PRIMARY KEY AUTOINCREMENT,
  uid INTEGER NOT NULL DEFAULT 0,
  isfirst INTEGER NOT NULL DEFAULT 0,
  create_date INTEGER NOT NULL DEFAULT 0,
  userip INTEGER NOT NULL DEFAULT 0,
  images INTEGER NOT NULL DEFAULT 0,
  files INTEGER NOT NULL DEFAULT 0,
  doctype INTEGER NOT NULL DEFAULT 0,
  quotepid INTEGER NOT NULL DEFAULT 0,
  message TEXT NOT NULL DEFAULT '',
  message_fmt TEXT NOT NULL DEFAULT ''
);
CREATE INDEX bbs_post_tid_pid ON bbs_post(tid, pid);
CREATE INDEX bbs_post_uid ON bbs_post(uid);

DROP TABLE IF EXISTS bbs_attach;
CREATE TABLE bbs_attach (
  aid INTEGER PRIMARY KEY AUTOINCREMENT,
  tid INTEGER NOT NULL DEFAULT 0,
  pid INTEGER NOT NULL DEFAULT 0,
  uid INTEGER NOT NULL DEFAULT 0,
  filesize INTEGER NOT NULL DEFAULT 0,
  width INTEGER NOT NULL DEFAULT 0,
  height INTEGER NOT NULL DEFAULT 0,
  filename TEXT NOT NULL DEFAULT '',
  orgfilename TEXT NOT NULL DEFAULT '',
  filetype TEXT NOT NULL DEFAULT '',
  create_date INTEGER NOT NULL DEFAULT 0,
  comment TEXT NOT NULL DEFAULT '',
  downloads INTEGER NOT NULL DEFAULT 0,
  credits INTEGER NOT NULL DEFAULT 0,
  golds INTEGER NOT NULL DEFAULT 0,
  rmbs INTEGER NOT NULL DEFAULT 0,
  isimage INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX bbs_attach_pid ON bbs_attach(pid);
CREATE INDEX bbs_attach_uid ON bbs_attach(uid);

DROP TABLE IF EXISTS bbs_mythread;
CREATE TABLE bbs_mythread (
  uid INTEGER NOT NULL DEFAULT 0,
  tid INTEGER NOT NULL DEFAULT 0,
  PRIMARY KEY (uid, tid)
);

DROP TABLE IF EXISTS bbs_mypost;
CREATE TABLE bbs_mypost (
  uid INTEGER NOT NULL DEFAULT 0,
  tid INTEGER NOT NULL DEFAULT 0,
  pid INTEGER NOT NULL DEFAULT 0,
  PRIMARY KEY (uid, pid)
);
CREATE INDEX bbs_mypost_tid ON bbs_mypost(tid);

DROP TABLE IF EXISTS bbs_session;
CREATE TABLE bbs_session (
  sid TEXT NOT NULL PRIMARY KEY,
  uid INTEGER NOT NULL DEFAULT 0,
  fid INTEGER NOT NULL DEFAULT 0,
  url TEXT NOT NULL DEFAULT '',
  ip INTEGER NOT NULL DEFAULT 0,
  useragent TEXT NOT NULL DEFAULT '',
  data TEXT NOT NULL DEFAULT '',
  bigdata INTEGER NOT NULL DEFAULT 0,
  last_date INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX bbs_session_ip ON bbs_session(ip);
CREATE INDEX bbs_session_fid ON bbs_session(fid);
CREATE INDEX bbs_session_uid_last_date ON bbs_session(uid, last_date);

DROP TABLE IF EXISTS bbs_session_data;
CREATE TABLE bbs_session_data (
  sid TEXT NOT NULL PRIMARY KEY,
  last_date INTEGER NOT NULL DEFAULT 0,
  data TEXT NOT NULL DEFAULT ''
);

DROP TABLE IF EXISTS bbs_modlog;
CREATE TABLE bbs_modlog (
  logid INTEGER PRIMARY KEY AUTOINCREMENT,
  uid INTEGER NOT NULL DEFAULT 0,
  tid INTEGER NOT NULL DEFAULT 0,
  pid INTEGER NOT NULL DEFAULT 0,
  subject TEXT NOT NULL DEFAULT '',
  comment TEXT NOT NULL DEFAULT '',
  rmbs INTEGER NOT NULL DEFAULT 0,
  create_date INTEGER NOT NULL DEFAULT 0,
  action TEXT NOT NULL DEFAULT ''
);
CREATE INDEX bbs_modlog_uid_logid ON bbs_modlog(uid, logid);
CREATE INDEX bbs_modlog_tid ON bbs_modlog(tid);

DROP TABLE IF EXISTS bbs_kv;
CREATE TABLE bbs_kv (
  k TEXT NOT NULL PRIMARY KEY,
  v TEXT NOT NULL DEFAULT '',
  expiry INTEGER NOT NULL DEFAULT 0
);

DROP TABLE IF EXISTS bbs_cache;
CREATE TABLE bbs_cache (
  k TEXT NOT NULL PRIMARY KEY,
  v TEXT NOT NULL DEFAULT '',
  expiry INTEGER NOT NULL DEFAULT 0
);

DROP TABLE IF EXISTS bbs_queue;
CREATE TABLE bbs_queue (
  queueid INTEGER NOT NULL DEFAULT 0,
  v INTEGER NOT NULL DEFAULT 0,
  expiry INTEGER NOT NULL DEFAULT 0
);
CREATE UNIQUE INDEX bbs_queue_queueid_v ON bbs_queue(queueid, v);
CREATE INDEX bbs_queue_expiry ON bbs_queue(expiry);

DROP TABLE IF EXISTS bbs_table_day;
CREATE TABLE bbs_table_day (
  `year` INTEGER NOT NULL DEFAULT 0,
  `month` INTEGER NOT NULL DEFAULT 0,
  `day` INTEGER NOT NULL DEFAULT 0,
  create_date INTEGER NOT NULL DEFAULT 0,
  `table` TEXT NOT NULL DEFAULT '',
  maxid INTEGER NOT NULL DEFAULT 0,
  `count` INTEGER NOT NULL DEFAULT 0,
  PRIMARY KEY (`year`, `month`, `day`, `table`)
);
