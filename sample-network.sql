-- Optional fictional test service for a fresh local development database ONLY.
USE transit_db;
START TRANSACTION;
INSERT INTO stops(code,name,latitude,longitude) VALUES
('TEST-A','Place des Martyrs',36.784,3.062),('TEST-B','Tafourah',36.771,3.059),
('TEST-C','Hamma',36.749,3.079),('TEST-D','Jardin d’Essai',36.746,3.087);
INSERT INTO routes(mode_id,short_name,long_name) SELECT mode_id,'TEST-M1','Place des Martyrs – Jardin d’Essai' FROM transport_modes WHERE code='METRO';
SET @r=LAST_INSERT_ID();
INSERT INTO route_stops(route_id,direction_id,stop_sequence,stop_id)
SELECT @r,d,IF(d=0,n,5-n),stop_id FROM
(SELECT stop_id,ROW_NUMBER() OVER(ORDER BY code) n FROM stops WHERE code IN ('TEST-A','TEST-B','TEST-C','TEST-D')) s
CROSS JOIN (SELECT 0 d UNION ALL SELECT 1) dirs;
INSERT INTO service_calendars VALUES(NULL,'Sample daily',1,1,1,1,1,1,1,CURDATE(),DATE_ADD(CURDATE(),INTERVAL 1 YEAR));
SET @service=LAST_INSERT_ID();
INSERT INTO trips(route_id,service_id,direction_id,headsign)
WITH RECURSIVE runs(n) AS (SELECT 0 UNION ALL SELECT n+1 FROM runs WHERE n<71)
SELECT @r,@service,d,IF(d=0,'Jardin d’Essai','Place des Martyrs') FROM runs CROSS JOIN (SELECT 0 d UNION ALL SELECT 1) dirs;
INSERT INTO stop_times(trip_id,stop_sequence,stop_id,arrival_time,departure_time)
SELECT trip_id,stop_sequence,stop_id,SEC_TO_TIME(seconds_after_midnight),SEC_TO_TIME(seconds_after_midnight) FROM (
 SELECT trip_id,stop_sequence,stop_id,18000+900*run_no+300*(stop_sequence-1) seconds_after_midnight FROM
 (SELECT trip_id,direction_id,ROW_NUMBER() OVER(PARTITION BY direction_id ORDER BY trip_id)-1 run_no FROM trips WHERE route_id=@r) t
 JOIN route_stops rs ON rs.route_id=@r AND rs.direction_id=t.direction_id
) schedule;
COMMIT;
