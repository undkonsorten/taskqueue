#
# Table structure for table 'tx_taskqueue_domain_model_task'
#
CREATE TABLE tx_taskqueue_domain_model_task (
	data longtext NOT NULL,
	status int(11) DEFAULT '0' NOT NULL,
	message text NULL,

	KEY status_crdate (status, crdate),
	KEY status_tstamp (status, tstamp),
	KEY status_runnable (status, start_date, priority),
	KEY name_status (name(100), status)
);
