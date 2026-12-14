s/: snapshot::answer_of\(\$issue, \$shortname\),/: (string) (answers::for_learner((int) (\$issue->courseid ?? 0), (int) (\$issue->userid ?? 0))[\$shortname] ?? ''),/
